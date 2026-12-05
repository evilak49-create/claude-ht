import { readFileSync } from 'node:fs';
import { TronWeb } from 'tronweb';
import { Vault } from './vault.mjs';
import { readSettings, secretFile } from './server.mjs';

async function deploy() {
    const settings = readSettings();
    if (settings.mode !== 'testnet') throw new Error('testnet_only');
    const network = 'TRC20';
    const conf = settings.networks[network];
    const vault = new Vault(process.env.CHAIN_DATABASE, Buffer.from(secretFile(process.env.CHAIN_MASTER_FILE),'base64'));
    const funding = vault.address(network,'platform:gas');
    const sdk = new TronWeb({ fullHost:conf.rpc });
    const reference = 'test-contract:nile:v1';
    let row = vault.db.prepare('SELECT hash,payload FROM signed_transactions WHERE reference=?').get(reference);

    if (!row) {
        const { abi,bytecode } = JSON.parse(readFileSync(new URL('./test-token.json', import.meta.url),'utf8'));
        const feeLimit = 200000000;
        if (await sdk.trx.getBalance(funding.address) < feeLimit) throw new Error('fund_platform_test_wallet');
        const tx = await sdk.transactionBuilder.createSmartContract({
            abi, bytecode:bytecode.slice(2), feeLimit, callValue:0, parameters:[],
        }, funding.address);
        const signed = await sdk.trx.sign(tx, vault.decrypt(funding).slice(2));
        row = { hash:signed.txID.toLowerCase(), payload:JSON.stringify(signed) };
        vault.db.prepare('INSERT INTO signed_transactions(reference,network,hash,payload) VALUES (?,?,?,?)')
            .run(reference,network,row.hash,row.payload);
    }

    const receipt = await sdk.solidityNode.request('walletsolidity/gettransactioninfobyid',{value:row.hash},'post');
    if (receipt.id) {
        if (receipt.result === 'FAILED' || receipt.receipt?.result !== 'SUCCESS' || !receipt.contract_address) {
            throw new Error('test_token_deploy_failed');
        }
        console.log(JSON.stringify({transaction_hash:row.hash,contract:TronWeb.address.fromHex(receipt.contract_address),decimals:6}));
        return;
    }

    try {
        const response = await sdk.trx.sendRawTransaction(JSON.parse(row.payload));
        if (!response.result && response.code !== 'DUP_TRANSACTION_ERROR') {
            console.log(JSON.stringify({transaction_hash:row.hash,status:'broadcast_unconfirmed',code:response.code}));
            return;
        }
    } catch { /* Retain exactly the same signed bytes for any retry. */ }
    console.log(JSON.stringify({transaction_hash:row.hash,status:'pending'}));
}

deploy().catch(error => {
    console.error(['fund_platform_test_wallet','test_token_deploy_failed'].includes(error.message) ? error.message : 'Nile test token deployment could not proceed');
    process.exitCode = 1;
});
