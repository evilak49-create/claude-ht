import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { Contract, ContractFactory, JsonRpcProvider, keccak256, Wallet } from 'ethers';
import ganache from 'ganache';
import { buildBepChain } from './chains.mjs';
import { makeHandler } from './server.mjs';
import { Vault } from './vault.mjs';
import { ChainWorker } from './worker.mjs';
import { ChainPayouts } from './payouts.mjs';
import { SweepFunding } from './sweep-funding.mjs';

test('BEP20 deposit, sweep and payout with a restricted receipt node settle on an isolated EVM chain', { timeout:30000 }, async t => {
    const chainProvider=ganache.provider({ chain:{ chainId:97, networkId:97 }, logging:{quiet:true} });
    const broadcastHashes = [];
    const receiptChecks = [];
    const server=createServer(async (request,response) => {
        let raw='';
        for await (const chunk of request) raw+=chunk;
        const payload=JSON.parse(raw);
        if (payload.method === 'eth_getTransactionReceipt' && ['/restricted', '/receipt'].includes(request.url)) {
            receiptChecks.push(request.url);
            if (request.url === '/restricted') {
                response.writeHead(403).end('Receipt lookup requires authorization');
                return;
            }
        }
        if (payload.method === 'eth_sendRawTransaction' && request.url === '/restricted') {
            broadcastHashes.push(keccak256(payload.params[0]));
        }
        try {
            let result;
            if (payload.method === 'eth_getBlockReceipts') {
                const block = await chainProvider.request({ method:'eth_getBlockByNumber', params:[payload.params[0], false] });
                result = await Promise.all(block.transactions.map(hash =>
                    chainProvider.request({ method:'eth_getTransactionReceipt',params:[hash] })));
            } else {
                result=await chainProvider.request({ method:payload.method,params:payload.params });
            }
            response.end(JSON.stringify({jsonrpc:'2.0',id:payload.id,result}));
        } catch(error) {
            response.end(JSON.stringify({jsonrpc:'2.0',id:payload.id,error:{code:error.code || -32000,message:error.message}}));
        }
    });
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    t.after(async () => {
        server.closeAllConnections();
        await new Promise(resolve=>server.close(resolve));
        await chainProvider.disconnect();
    });
    const rpcUrl='http://127.0.0.1:'+server.address().port;
    const rpc=new JsonRpcProvider(rpcUrl,{chainId:97,name:'isolated-bep-test'},{batchMaxCount:1,cacheTimeout:-1});
    t.after(()=>rpc.destroy());

    const dir=mkdtempSync(join(tmpdir(),'rental-chain-evm-'));
    const vault=new Vault(join(dir,'wallets.sqlite'),randomBytes(32));
    t.after(()=>{vault.db.close();rmSync(dir,{recursive:true});});
    const escrowKey=Object.values(chainProvider.getInitialAccounts())[0].secretKey;
    const dest=vault.provision('BEP20','platform:treasury');
    const member=vault.provision('BEP20','member:1');

    const artifact=JSON.parse(readFileSync(new URL('./test-token.json',import.meta.url),'utf8'));
    const signer=new Wallet(escrowKey,rpc);
    const contract=await new ContractFactory(artifact.abi,artifact.bytecode,signer).deploy();
    await contract.deploymentTransaction().wait();
    const address=(await contract.getAddress()).toLowerCase();
    const balanceReader=new Contract(address,artifact.abi,rpc);
    const scanFrom=(await rpc.getBlockNumber())+1;
    const conf={ rpc:rpcUrl,confirmations:1,maxGasPrice:'25000000000',
        tokens:[{token:'USDT',contract:address,decimals:6}],scanFrom };
    const chain=buildBepChain(conf);
    const notifications=[];
    const settings={token:'isolated-auth-token',networks:{BEP20:conf},callback:'http://test/callback',webhookSecret:'integration-secret'};
    const payouts = new ChainPayouts(vault, { BEP20: buildBepChain({ ...conf, rpc: rpcUrl + '/restricted', receiptRpc: rpcUrl + '/receipt' }) }, settings);
    const funding = new SweepFunding(vault, payouts, settings);
    const source = signer.address.toLowerCase();
    payouts.enroll({ network:'BEP20',address:source,reference:'payout-key:BEP20:'+source,key_prefix:escrowKey.slice(2,34) });
    const worker=new ChainWorker(vault,{BEP20:chain},settings,
        async (_url,request)=>{ notifications.push(JSON.parse(request.body)); return {status:204}; }, funding);
    await worker.scan('BEP20');

    const deposit=await contract.transfer(member.address,12500000n);
    await deposit.wait();
    await chainProvider.request({method:'evm_mine',params:[]});
    await new Promise(resolve=>setTimeout(resolve,350));
    await worker.scan('BEP20');
    await worker.deliver();
    assert.equal(notifications[0].amount,'12.5');
    assert.equal(notifications[0].transaction_hash,deposit.hash.slice(2));
    assert.equal(await rpc.getBalance(member.address),0n);

    const handler = makeHandler(vault, worker, settings);
    async function check(body) {
        let status, result;
        await handler({
            method:'POST', url:'/deposit-checks',
            headers:{authorization:'Bearer '+settings.token,'idempotency-key':body.reference},
            async *[Symbol.asyncIterator]() { yield Buffer.from(JSON.stringify({network:'BEP20',token:'USDT',contract:address,address:member.address,...body})); },
        }, { writeHead: code=>{status=code;}, end: json=>{result=JSON.parse(json);} });
        return {status,result};
    }
    assert.deepEqual(await check({reference:'deposit-check:1'}),{status:202,result:{status:'watching'}});
    const verification={reference:'deposit-verify:1:123',transaction_hash:deposit.hash.slice(2)};
    assert.equal((await check({...verification,address:dest.address})).status,422);
    assert.deepEqual(await check(verification),{status:202,result:{status:'confirmed'}});
    await worker.deliver();
    assert.deepEqual(notifications.splice(1),[notifications[0]]);

    funding.authorize({ reference:'sweep-batch:1',network:'BEP20',token:'USDT',source_address:source,
        address:dest.address,key_suffix:escrowKey.slice(34) });
    worker.approve({
        reference:'sweep:1:1',network:'BEP20',token:'USDT',contract:address,key_reference:member.key_reference,
        source_address:member.address,address:dest.address,source_transaction_hash:notifications[0].transaction_hash,
        source_transfer_index:notifications[0].transfer_index,amount:'12.5',funding_batch:'sweep-batch:1',
    });
    await worker.sweep('BEP20');
    assert.equal(vault.db.prepare('SELECT state FROM jobs').get().state,'waiting_fee');
    assert.equal(vault.db.prepare('SELECT count(*) AS count FROM signed_transactions').get().count,0);
    assert.equal(funding.status('sweep-batch:1', 'BEP20')[0].stage, 'ready');
    assert.equal(funding.status('sweep-batch:1', 'BEP20')[0].fee_hash, null);
    const firstFee = vault.db.prepare('SELECT hash FROM sweep_fees').get().hash;
    assert.ok(firstFee);
    assert.equal(await rpc.getTransactionReceipt('0x' + firstFee), null);
    for (let i=0;i<8 && notifications.length<2;i++) {
        vault.db.prepare('UPDATE jobs SET next_check_at=0').run();
        await worker.sweep('BEP20');
        await chainProvider.request({method:'evm_mine',params:[]});
        await new Promise(resolve=>setTimeout(resolve,320));
        await worker.deliver();
    }
    const completed=notifications[1];
    assert.equal(completed.status,'completed');
    assert.equal(await balanceReader.balanceOf(dest.address),12500000n);
    assert.equal(await balanceReader.balanceOf(member.address),0n);
    const paidFee = await rpc.getTransaction('0x' + firstFee);
    assert.equal(paidFee.from.toLowerCase(), source);
    assert.equal(paidFee.to.toLowerCase(), member.address);
    assert.equal(funding.status('sweep-batch:1', 'BEP20')[0].stage, 'funded');
    assert.deepEqual(vault.db.prepare('SELECT reference FROM signed_transactions').all().map(row => row.reference),['sweep:1:1:token']);

    const prepaid = vault.provision('BEP20','member:2');
    const second = await contract.transfer(prepaid.address, 750000n);
    await second.wait();
    const third = await contract.transfer(prepaid.address, 1250000n);
    await third.wait();
    await (await contract.transfer(prepaid.address, 500000n)).wait();
    await chainProvider.request({method:'evm_mine',params:[]});
    await new Promise(resolve=>setTimeout(resolve,350));
    await worker.scan('BEP20');
    await worker.deliver();
    const incoming = notifications.filter(item => [second.hash.slice(2), third.hash.slice(2)].includes(item.transaction_hash));
    assert.equal(incoming.length, 2);
    worker.approve({
        reference:'sweep:2:1',network:'BEP20',token:'USDT',contract:address,key_reference:prepaid.key_reference,
        source_address:prepaid.address,address:dest.address,credits:incoming.map(item => ({
            source_transaction_hash:item.transaction_hash,source_transfer_index:item.transfer_index,amount:item.amount,
        })),amount:'2',funding_batch:'sweep-batch:1',
    });
    await worker.sweep('BEP20');
    const grouped = () => funding.status('sweep-batch:1','BEP20').find(row => row.reference === 'sweep:2:1');
    assert.equal(grouped().stage,'ready');
    const transfer = await balanceReader.transfer.populateTransaction(dest.address, 2500000n);
    const estimated = await rpc.estimateGas({ ...transfer,from:prepaid.address,gasPrice:0n });
    assert.ok(estimated < 100000n);
    const price = (await rpc.getFeeData()).gasPrice;
    await (await signer.sendTransaction({ to:prepaid.address,value:estimated*price })).wait();
    for (let i=0; i<6 && !notifications.some(item=>item.reference==='sweep:2:1'); i++) {
        vault.db.prepare('UPDATE jobs SET next_check_at=0').run();
        await worker.sweep('BEP20');
        await chainProvider.request({method:'evm_mine',params:[]});
        await new Promise(resolve=>setTimeout(resolve,320));
        await worker.deliver();
    }
    const skipped = grouped();
    assert.equal(skipped.state,'completed');
    assert.equal(skipped.fee_hash,null);
    assert.equal(skipped.signed_amount,'2.5');
    assert.equal(await balanceReader.balanceOf(prepaid.address),0n);
    assert.equal(await balanceReader.balanceOf(dest.address),15000000n);

    await payouts.authorize({
        reference: 'withdrawal:1', network: 'BEP20', token: 'USDT', source_address: source,
        address: dest.address, amount_cents: 1000, key_suffix: escrowKey.slice(34),
    });
    const signed = vault.db.prepare('SELECT hash FROM signed_transactions WHERE reference=?').get('withdrawal:1');
    assert.equal(await rpc.getTransactionReceipt('0x' + signed.hash), null);
    await payouts.tick('BEP20');
    await chainProvider.request({ method: 'evm_mine', params: [] });
    await new Promise(resolve => setTimeout(resolve, 350));
    vault.db.exec('UPDATE payouts SET due_at=0');
    await payouts.tick('BEP20');
    await worker.deliver();
    await payouts.tick('BEP20');
    assert.deepEqual(broadcastHashes, ['0x' + signed.hash]);
    assert.deepEqual(receiptChecks, ['/restricted', '/receipt', '/restricted', '/receipt']);
    assert.equal(notifications.at(-1).status, 'completed');
    assert.equal(notifications.at(-1).transaction_hash, signed.hash);
    assert.equal(await balanceReader.balanceOf(dest.address), 25000000n);
});
