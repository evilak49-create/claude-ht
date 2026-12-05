import { readFileSync } from 'node:fs';
import { ContractFactory, FetchRequest, JsonRpcProvider, Transaction, Wallet } from 'ethers';
import { Vault } from './vault.mjs';
import { readSettings, secretFile } from './server.mjs';

async function deploy() {
    const settings = readSettings();
    if (settings.mode !== 'testnet') throw new Error('testnet_only');
    const conf = settings.networks.BEP20;
    const vault = new Vault(process.env.CHAIN_DATABASE, Buffer.from(secretFile(process.env.CHAIN_MASTER_FILE),'base64'));
    const funding = vault.address('BEP20','platform:gas');
    const request = new FetchRequest(conf.rpc);
    request.timeout = 12000;
    const rpc = new JsonRpcProvider(request,{chainId:97,name:'bsc-testnet'},{batchMaxCount:1});
    if ((await rpc.getNetwork()).chainId !== 97n) throw new Error('wrong_chain');
    const signer = new Wallet(vault.decrypt(funding), rpc);
    const reference = 'test-contract:bep20:v1';
    let row = vault.db.prepare('SELECT hash,payload FROM signed_transactions WHERE reference=?').get(reference);
    if (!row) {
        const { abi,bytecode } = JSON.parse(readFileSync(new URL('./test-token.json', import.meta.url),'utf8'));
        const tx = await new ContractFactory(abi, bytecode, signer).getDeployTransaction();
        const estimate = await rpc.estimateGas({...tx,from:signer.address});
        const gasLimit = estimate * 12n / 10n + 1n;
        const gasPrice = (await rpc.getFeeData()).gasPrice;
        if (!gasPrice || gasPrice > BigInt(conf.maxGasPrice)) throw new Error('gas_ceiling');
        if (await rpc.getBalance(signer.address) < gasPrice * gasLimit) throw new Error('fund_platform_test_wallet');
        const nonce = await rpc.getTransactionCount(signer.address,'pending');
        const signed = await signer.signTransaction({...tx,nonce,chainId:97,type:0,gasLimit,gasPrice});
        row = { hash:Transaction.from(signed).hash.slice(2),payload:JSON.stringify(signed) };
        vault.db.prepare('INSERT INTO signed_transactions(reference,network,hash,payload) VALUES (?,?,?,?)')
            .run(reference,'BEP20',row.hash,row.payload);
    }

    const hash = '0x'+row.hash;
    const receipt = await rpc.getTransactionReceipt(hash);
    if (receipt) {
        if (receipt.status !== 1 || !receipt.contractAddress) throw new Error('test_token_deploy_failed');
        console.log(JSON.stringify({ transaction_hash:hash, contract:receipt.contractAddress.toLowerCase(), decimals:6 }));
        return;
    }
    try { await rpc.broadcastTransaction(JSON.parse(row.payload)); }
    catch { /* Poll the same persisted hash on the next run. */ }
    console.log(JSON.stringify({ transaction_hash:hash, status:'pending' }));
}

deploy().catch(error => {
    console.error(error.message === 'fund_platform_test_wallet' ? error.message : 'test token deployment could not proceed');
    process.exitCode = 1;
});
