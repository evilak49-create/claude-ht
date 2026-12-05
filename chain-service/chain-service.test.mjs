import assert from 'node:assert/strict';
import { randomBytes, createHmac } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Readable } from 'node:stream';
import test from 'node:test';
import { Wallet, Transaction } from 'ethers';
import { TronWeb } from 'tronweb';
import { Vault, addressFor } from './vault.mjs';
import { depositEvent } from './chains.mjs';
import { ChainWorker } from './worker.mjs';
import { makeHandler } from './server.mjs';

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
