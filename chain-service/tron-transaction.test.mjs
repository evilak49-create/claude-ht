import assert from 'node:assert/strict';
import test from 'node:test';
import { Wallet, SigningKey, computeAddress, Interface } from 'ethers';
import { TronWeb, utils } from 'tronweb';
import { addressFor } from './vault.mjs';

test('TRON signs actual TRC20 transfer bytes with the deposit wallet', async () => {
    const sender = Wallet.createRandom();
    const receiver = Wallet.createRandom();
    const contract = Wallet.createRandom();
    const from = addressFor('TRC20',sender.privateKey);
    const to = addressFor('TRC20',receiver.privateKey);
    const token = addressFor('TRC20',contract.privateKey);
    const abi = new Interface(['function transfer(address,uint256) returns (bool)']);
    const call = abi.encodeFunctionData('transfer',[receiver.address,12500000n]).slice(2);
    const created = {
        visible:false,
        raw_data:{
            contract:[{
                type:'TriggerSmartContract',
                parameter:{ type_url:'type.googleapis.com/protocol.TriggerSmartContract', value:{
                    owner_address:TronWeb.address.toHex(from), contract_address:TronWeb.address.toHex(token),
                    data:call, call_value:0,
                } },
            }],
            ref_block_bytes:'0001', ref_block_hash:'0123456789abcdef',
            timestamp:Date.now(), expiration:Date.now()+60000, fee_limit:40000000,
        },
    };
    const encoded=utils.transaction.txJsonToPb(created);
    created.raw_data_hex=utils.transaction.txPbToRawDataHex(encoded);
    created.txID=utils.transaction.txPbToTxID(encoded).replace(/^0x/,'');
    const sdk = new TronWeb({fullHost:'https://nile.trongrid.io'});
    const signed = await sdk.trx.sign(created,sender.privateKey.slice(2));
    const recovered = computeAddress(SigningKey.recoverPublicKey('0x'+signed.txID, '0x'+signed.signature[0]));
    assert.equal(recovered.toLowerCase(),sender.address.toLowerCase());
    assert.equal('41'+receiver.address.slice(2).toLowerCase(),TronWeb.address.toHex(to).toLowerCase());
    assert.equal(signed.raw_data.contract[0].parameter.value.data,call);
});
