import assert from 'node:assert/strict';
import { randomBytes, createHmac } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Readable } from 'node:stream';
import test from 'node:test';
import { Wallet, Transaction, SigningKey, computeAddress } from 'ethers';
import { TronWeb, utils } from 'tronweb';
import { Vault, addressFor } from './vault.mjs';
import { depositEvent } from './chains.mjs';
import { ChainWorker } from './worker.mjs';
import { makeHandler } from './server.mjs';
import { ChainPayouts } from './payouts.mjs';
import { SweepFunding } from './sweep-funding.mjs';

function fixture(t) {
    const path = mkdtempSync(join(tmpdir(), 'rental-custody-'));
    const key = randomBytes(32);
    const file = join(path, 'wallets.sqlite');
    const vault = new Vault(file, key);
    t.after(() => { vault.db.close(); rmSync(path, { recursive:true }); });
    return { key, file, vault };
}

test('both networks reuse the same member wallet while storing authenticated ciphertext only', t => {
    const { vault, key, file } = fixture(t);
    const tron = vault.provision('TRC20','member:1');
    const bsc = vault.provision('BEP20','member:1');
    assert.equal(vault.provision('TRC20','member:1').address, tron.address);
    assert.equal(vault.provision('BEP20','member:1').address, bsc.address);
    assert.ok(TronWeb.isAddress(tron.address));
    assert.equal(addressFor('TRC20', vault.decrypt(tron)), tron.address);
    assert.equal(addressFor('BEP20', vault.decrypt(bsc)), bsc.address);
    assert.notEqual(vault.decrypt(tron), vault.decrypt(bsc));
    assert.equal(readFileSync(file + '-wal').includes(Buffer.from(vault.decrypt(tron))), false);
    assert.throws(() => vault.decrypt({ ...tron, owner:'member:2' }));
    const wrongKeyVault = new Vault(file, randomBytes(32));
    try { assert.throws(() => wrongKeyVault.decrypt(tron)); } finally { wrongKeyVault.db.close(); }
    const reopened = new Vault(file, key);
    try { assert.equal(reopened.decrypt(reopened.byKey(bsc.key_reference)), vault.decrypt(bsc)); } finally { reopened.db.close(); }
});

async function call(handler, method, url, body, token = 'test-authorized-token') {
    const request = Readable.from(body ? [Buffer.from(JSON.stringify(body))] : []);
    request.method = method;
    request.url = url;
    request.headers = { authorization: 'Bearer ' + token, 'idempotency-key': body?.reference };
    let status, responseBody;
    await handler(request, { writeHead: value => { status = value; }, end: payload => { responseBody = JSON.parse(payload); } });
    return { status, body: responseBody };
}

test('TRC20 authorizes a split funding key and waits for the signed TRX transfer before sweeping', async t => {
    const network = 'TRC20';
    const { vault, file } = fixture(t);
    const payer = Wallet.createRandom();
    const sender = addressFor(network, payer.privateKey);
    const member = vault.provision(network, 'member:7');
    const treasury = vault.provision(network, 'platform:treasury');
    const contract = vault.provision(network, 'test:contract').address;
    const settings = { token:'test-authorized-token', networks:{TRC20:{tokens:[{ token:'USDT', contract, decimals:6 }]}} };
    const trxUnits = 43_000_000n;
    const tokenUnits = 12_500_000n;
    const receipts = new Map();
    const broadcasts = [];
    const draftAmounts = [];
    let existingTrx = 0n;
    let tokenSigned = 0;
    let liveBalance = tokenUnits;
    const chain = {
        head: () => 12,
        tokenBalance: () => liveBalance,
        receipt: hash => receipts.get(hash),
        broadcast: async signed => { broadcasts.push(signed.hash); },
        prepare: async (wallet, key, target) => {
            if (target.contract) {
                assert.equal(addressFor(network, key), member.address);
                assert.equal(target.destination, treasury.address);
                assert.equal(target.units, tokenUnits);
                if (receipts.size === 0) return { shortfall: trxUnits - existingTrx };
                tokenSigned++;
                return { hash:'b'.repeat(64), payload:{ mockToken: true } };
            }
            assert.equal(wallet.address, sender);
            assert.equal(target.units, trxUnits - existingTrx);
            draftAmounts.push(target.units);
            assert.equal(target.destination, member.address);
            const tx = { visible:false, raw_data:{
                contract:[{ type:'TransferContract', parameter:{ type_url:'type.googleapis.com/protocol.TransferContract', value:{
                    owner_address:TronWeb.address.toHex(sender), to_address:TronWeb.address.toHex(member.address), amount:Number(target.units),
                } } }], ref_block_bytes:'0001', ref_block_hash:'0123456789abcdef', timestamp:Date.now(), expiration:Date.now()+60000,
            } };
            const encoded = utils.transaction.txJsonToPb(tx);
            tx.raw_data_hex = utils.transaction.txPbToRawDataHex(encoded);
            tx.txID = utils.transaction.txPbToTxID(encoded).replace(/^0x/, '');
            const tron = new TronWeb({ fullHost:'https://nile.trongrid.io' });
            const payload = await tron.trx.sign(tx, key.slice(2));
            assert.equal(computeAddress(SigningKey.recoverPublicKey('0x'+payload.txID, '0x'+payload.signature[0])), payer.address);
            return { hash:payload.txID, payload };
        },
    };
    const chains = { TRC20:chain };
    const payouts = new ChainPayouts(vault, chains, settings);
    const funding = new SweepFunding(vault, payouts, settings);
    const worker = new ChainWorker(vault, chains, settings, fetch, funding);
    const handler = makeHandler(vault, worker, settings, payouts);
    const prefix = payer.privateKey.slice(2, 12);
    const suffix = payer.privateKey.slice(12);
    payouts.enroll({ network,address:sender,reference:`payout-key:${network}:${sender}`,key_prefix:prefix });
    const data = { network,reference:'sweep-batch:3',token:'USDT',address:treasury.address,source_address:sender,key_suffix:suffix };
    assert.equal((await call(handler,'POST','/sweep-funding/authorize',{...data,key_suffix:'wrong'})).status,422);
    assert.equal((await call(handler,'POST','/sweep-funding/authorize',data)).status,202);
    assert.equal(readFileSync(file+'-wal').includes(Buffer.from(suffix)), false);

    const sourceHash = 'a'.repeat(64);
    vault.notify('deposit:TRC20:'+sourceHash+':0', { address:member.address,token:'USDT',contract,amount:'12' });
    vault.notify('deposit:TRC20:'+sourceHash+':1', { address:member.address,token:'USDT',contract,amount:'0.7' });
    vault.db.exec('UPDATE notifications SET delivered=1');
    const transfer = { reference:'sweep:7:1',network,token:'USDT',address:treasury.address,contract,fee_payer:'payout_account',
        funding_batch:data.reference,key_reference:member.key_reference,source_address:member.address,
        credits:[{ source_transaction_hash:sourceHash,source_transfer_index:0,amount:'12' },
            { source_transaction_hash:sourceHash,source_transfer_index:1,amount:'0.7' }] };
    assert.equal((await call(handler,'POST','/sweeps',transfer)).status,202);
    assert.equal((await call(handler,'POST','/sweeps',{...transfer,reference:'sweep:8:1',credits:[transfer.credits[1]]})).status,409);
    const step = async () => { vault.db.exec('UPDATE jobs SET next_check_at=0'); await worker.sweep(network); };
    const state = () => funding.status(data.reference, network)[0];
    await step();
    assert.equal(state().stage,'ready');
    assert.equal(state().fee_hash,null);
    existingTrx = 1_000_000n;
    await step();
    assert.deepEqual(draftAmounts,[trxUnits,trxUnits - existingTrx]);
    assert.deepEqual(broadcasts,[]);
    await step();
    const feeHash = state().fee_hash;
    assert.equal(state().stage,'confirming');
    assert.equal(payouts.sourceBusy(network, sender),true);
    await step();
    assert.equal(tokenSigned,0);
    assert.deepEqual(broadcasts,[feeHash,feeHash]);
    vault.db.exec("UPDATE sweep_fees SET stage='verify'; UPDATE jobs SET state='verify'");
    await step();
    assert.deepEqual(broadcasts,[feeHash,feeHash]);
    receipts.set(feeHash,{ ok:true, transfers:[] });
    await step();
    assert.equal(state().stage,'funded');
    await step();
    assert.equal(tokenSigned,1);
    liveBalance=0n;
    receipts.set('b'.repeat(64), {ok:true,transfers:[{source:member.address,address:treasury.address,contract,units:tokenUnits}]});
    await step();
    assert.equal(state().state,'completed');
    const status = await call(handler,'POST','/sweep-funding/status',{reference:data.reference,network});
    assert.equal(status.body.jobs[0].fee_hash,feeHash);
    assert.equal(status.body.jobs[0].signed_amount,'12.5');
    assert.equal(JSON.stringify(status).includes(suffix),false);
    const newCredit={source_transaction_hash:'c'.repeat(64),source_transfer_index:0,amount:'1'};
    vault.notify('deposit:TRC20:'+newCredit.source_transaction_hash+':0', {address:member.address,token:'USDT',contract,amount:'1'});
    vault.db.exec('UPDATE notifications SET delivered=1');
    assert.equal((await call(handler,'POST','/sweeps',{...transfer,reference:'sweep:9:1',credits:[newCredit]})).status,202);
    await step();
    const empty=funding.status(data.reference,network).find(row=>row.reference==='sweep:9:1');
    assert.equal(empty.state,'empty');
    assert.equal(empty.fee_hash,null);
    assert.equal(empty.token_hash,null);
    assert.equal(tokenSigned,1);
});

test('the address API authenticates callers, returns only a public locator, and verifies legacy bindings', async t => {
    const { vault } = fixture(t);
    const handler = makeHandler(vault, {}, { token: 'test-authorized-token' });
    const body = { reference: 'address:BEP20:7', network: 'BEP20', member_reference: '7' };
    assert.equal((await call(handler, 'POST','/addresses',body,'bad-token')).status,401);
    const reply = await call(handler, 'POST','/addresses',body);
    assert.equal(reply.status,200);
    assert.deepEqual(Object.keys(reply.body).sort(), ['address','key_reference']);
    const resolve = { ...body, reference:'resolve-address:BEP20:7', address:reply.body.address };
    assert.deepEqual(await call(handler,'POST','/addresses/resolve',resolve), reply);
    assert.equal((await call(handler,'POST','/addresses/resolve',{...resolve,address:'0x'+'1'.repeat(40)})).status,404);
    assert.equal((await call(handler,'POST','/addresses/resolve',{...resolve,member_reference:'8',reference:'resolve-address:BEP20:8'})).status,404);
});

test('a test vault cannot be started as a mainnet vault', t => {
    const { vault } = fixture(t);
    vault.provision('TRC20','member:1');
    assert.throws(() => vault.bindMode('mainnet'), /vault_mode_mismatch/);
    vault.bindMode('testnet');
    assert.throws(() => vault.bindMode('mainnet'), /vault_mode_mismatch/);
    const fresh = fixture(t).vault;
    fresh.bindMode('mainnet');
    assert.throws(() => fresh.bindMode('testnet'), /vault_mode_mismatch/);
});

for (const network of ['BEP20', 'TRC20']) {
    test(network + ' waits for manual funding and retries only the signed token transfer', async t => {
        const { vault } = fixture(t);
        const source = vault.provision(network,'member:7');
        const sponsor = vault.provision(network,'platform:gas');
        const treasury = vault.provision(network,'platform:treasury');
        const token = vault.provision(network,'test:contract');
        const mockFabric = { head:10, receipts:new Map(), signed:[], broadcasts:[], remainingGas:1n };
        const credited = { units:25000000n, address:source.address, contract:token.address, transaction_hash:'a'.repeat(64), transfer_index:0 };
        const chain = {
            head: () => mockFabric.head,
            scan: () => [credited],
            prepare: async (wallet,secret,tx) => {
                assert.equal(wallet.address, source.address);
                assert.equal(tx.contract, token.address);
                if (mockFabric.remainingGas > 0n) return { shortfall: mockFabric.remainingGas };
                assert.equal(addressFor(network,secret),wallet.address);
                let payload;
                if (network === 'BEP20') {
                    payload = await new Wallet(secret).signTransaction({
                        chainId:97,to:tx.destination,value:tx.contract ? 0n : tx.units, nonce:mockFabric.signed.length,
                        gasLimit:100000n, gasPrice:1n, type:0,
                    });
                    assert.equal(Transaction.from(payload).from.toLowerCase(),wallet.address);
                } else {
                    const web = new TronWeb({ fullHost: 'https://api.nileex.io' });
                    const message = JSON.stringify({ from:wallet.address, to:tx.destination, amount:String(tx.units) });
                    payload = await web.trx.signMessageV2(message, secret.slice(2));
                    assert.equal(await web.trx.verifyMessageV2(message,payload),wallet.address);
                    assert.equal(typeof payload,'string');
                }
                const hash=(mockFabric.signed.length+2).toString(16).repeat(64);
                mockFabric.signed.push({ hash, sender:wallet.address, tx });
                return { hash,payload };
            },
            broadcast: async tx => {
                mockFabric.broadcasts.push(tx.hash);
                if (mockFabric.broadcasts.length === 1) throw new Error('timeout');
            },
            receipt: hash => mockFabric.receipts.get(hash),
        };
        const tokenConf = { token:'USDT', contract:token.address, decimals:6 };
        const settings = { token:'test-authorized-token', callback:'http://127.0.0.1/callback', webhookSecret:'isolated-test-webhook',
            networks:{[network]:{ tokens:[tokenConf], confirmations:2, scanFrom:5 }} };
        const delivered=[];
        const worker = new ChainWorker(vault,{[network]:chain},settings,async (_, request) => {
            assert.equal(request.headers['X-Payment-Signature'], createHmac('sha256',settings.webhookSecret)
                .update(request.headers['X-Payment-Timestamp']+'.'+request.body).digest('hex'));
            delivered.push(JSON.parse(request.body));
            return {status:204};
        });
        await worker.scan(network);
        await worker.scan(network);
        await worker.deliver();
        assert.deepEqual(delivered,[depositEvent(network,tokenConf,credited,2)]);
        assert.equal(delivered[0].amount,'25');
        await worker.sweep(network);
        assert.equal(mockFabric.signed.length,0);

        const body = { reference:'sweep:1:1', network, token:'USDT', contract:token.address, key_reference:source.key_reference,
            fee_payer:'platform', address:treasury.address, source_address:source.address, source_transaction_hash:credited.transaction_hash,
            source_transfer_index:0, amount:'25',
        };
        const handler = makeHandler(vault,worker,settings);
        assert.equal((await call(handler,'POST','/sweeps',{...body,address:sponsor.address})).status,422);
        assert.equal((await call(handler,'POST','/sweeps',body)).status,202);
        assert.equal((await call(handler,'POST','/sweeps',body)).status,202);
        assert.equal((await call(handler,'POST','/sweeps',{...body,reference:'sweep:2:1'})).status,409);
        await worker.sweep(network);
        await worker.sweep(network);
        const waiting = await call(handler,'POST','/sweeps',body);
        assert.equal(waiting.status,202);
        assert.equal(waiting.body.status,'waiting_fee');
        assert.equal(mockFabric.signed.length,0);
        assert.equal(mockFabric.broadcasts.length,0);
        mockFabric.remainingGas=0n;
        vault.db.prepare('UPDATE jobs SET next_check_at=0').run();
        await worker.sweep(network);
        await worker.sweep(network);
        assert.equal(mockFabric.signed.length,1);
        assert.deepEqual(mockFabric.broadcasts,[mockFabric.signed[0].hash,mockFabric.signed[0].hash]);
        assert.equal(mockFabric.signed[0].sender,source.address);
        assert.equal(mockFabric.signed[0].tx.units,25000000n);
        mockFabric.receipts.set(mockFabric.signed[0].hash,{ok:true,transfers:[{
            source:source.address, address:treasury.address, contract:token.address, units:25000000n,
        }]});
        await worker.sweep(network);
        await worker.deliver();
        assert.equal(delivered.length,2);
        assert.equal(delivered[1].status,'completed');
        assert.equal(delivered[1].transaction_hash,mockFabric.signed[0].hash);
    });
}
