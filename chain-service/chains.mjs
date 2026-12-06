import { Contract, FetchRequest, Interface, JsonRpcProvider, Transaction, Wallet, formatUnits } from 'ethers';
import { TronWeb } from 'tronweb';
import { normalizeAddress } from './vault.mjs';

const tokenAbi = ['function transfer(address,uint256) returns (bool)', 'event Transfer(address indexed from,address indexed to,uint256 value)'];
const tokenInterface = new Interface(tokenAbi);
const transferTopic = tokenInterface.getEvent('Transfer').topicHash.toLowerCase();
const isTokenTransfer = log => log.topics?.length === 3 && log.topics[0].toLowerCase() === transferTopic;

function evmTransfer(log) {
    const parsed = tokenInterface.parseLog(log);
    return {
        source: parsed.args.from.toLowerCase(),
        address: parsed.args.to.toLowerCase(),
        units: parsed.args.value,
        transaction_hash: log.transactionHash.slice(2).toLowerCase(),
        transfer_index: log.index ?? Number.parseInt(log.logIndex, 16),
        contract: log.address.toLowerCase(),
    };
}

const tronAddress = value => TronWeb.address.fromHex('41' + value.replace(/^0x/, '').slice(-40));
function tronTransfers(info) {
    if (info.result === 'FAILED' || (info.receipt?.result && info.receipt.result !== 'SUCCESS')) return [];
    return (info.log || []).flatMap((log, index) => {
        if (log.topics?.length !== 3 || '0x' + log.topics[0].toLowerCase() !== transferTopic || !/^[0-9a-f]{64}$/i.test(log.data)) return [];
        return [{
            source: tronAddress(log.topics[1]), address: tronAddress(log.topics[2]), units: BigInt('0x' + log.data),
            transaction_hash: info.id.toLowerCase(), transfer_index: index, contract: tronAddress(log.address),
        }];
    });
}

function bepProvider(url, chainId) {
    const request = new FetchRequest(url);
    request.timeout = 12000;
    return new JsonRpcProvider(request, { chainId, name: chainId === 56 ? 'bsc-mainnet' : 'bsc-testnet' }, { batchMaxCount: 1 });
}

export function buildBepChain(settings, chainId = 97) {
    const rpc = bepProvider(settings.rpc, chainId);
    const receiptRpc = settings.receiptRpc && settings.receiptRpc !== settings.rpc
        ? bepProvider(settings.receiptRpc, chainId) : null;
    return {
        async head() {
            if ((await rpc.getNetwork()).chainId !== BigInt(chainId)) throw new Error('wrong_chain');
            return rpc.getBlockNumber();
        },
        async scan(from, to, members) {
            if (!members.length || !settings.tokens.length) return [];
            const enrolled = new Set(members);
            const contracts = new Set(settings.tokens.map(token => token.contract));
            const transfers = [];
            if (chainId === 56) {
                for (let index = 0; index < members.length; index += 100) {
                    const recipients = members.slice(index, index + 100).map(address => '0x' + address.slice(2).padStart(64, '0'));
                    const logs = await rpc.getLogs({ address: [...contracts], fromBlock: from, toBlock: to, topics: [transferTopic, null, recipients] });
                    for (const log of logs) {
                        if (log.removed || !isTokenTransfer(log) || !contracts.has(log.address.toLowerCase())) continue;
                        const transfer = evmTransfer(log);
                        if (enrolled.has(transfer.address)) transfers.push(transfer);
                    }
                }
                return transfers;
            }
            for (let num = from; num <= to; num += 4) {
                const finish = Math.min(num + 3, to);
                const blocks = await Promise.all(Array.from({ length: finish - num + 1 }, async (_, i) => {
                    const block = '0x' + (num + i).toString(16);
                    const receipts = await rpc.send('eth_getBlockReceipts', [block]);
                    if (!Array.isArray(receipts) || receipts.some(receipt => receipt.blockNumber !== block)) {
                        throw new Error('invalid_bep20_receipts');
                    }
                    return receipts.filter(receipt => receipt.status === '0x1').flatMap(receipt => receipt.logs);
                }));
                for (const log of blocks.flat()) {
                    if (isTokenTransfer(log) && contracts.has(log.address.toLowerCase())) {
                        const transfer = evmTransfer(log);
                        if (enrolled.has(transfer.address)) transfers.push(transfer);
                    }
                }
            }
            return transfers;
        },
        async prepare(wallet, key, target) {
            const signer = new Wallet(key, rpc);
            const tx = target.contract
                ? await new Contract(target.contract, tokenAbi, signer).transfer.populateTransaction(target.destination, target.units)
                : { to: target.destination, value: target.units };
            const gasPrice = (await rpc.getFeeData()).gasPrice;
            if (!gasPrice || gasPrice > BigInt(settings.maxGasPrice)) throw new Error('gas_price_limit');
            const confirmedBlock = Math.max(0, await rpc.getBlockNumber() - settings.confirmations + 1);
            const balance = await rpc.getBalance(wallet.address, confirmedBlock);
            const automaticReserve = target.contract && target.fundFees ? gasPrice * 100000n : 0n;
            if (balance < automaticReserve) return { shortfall: automaticReserve - balance };
            const minimum = gasPrice * 21000n + (tx.value || 0n);
            if (balance < minimum) return { shortfall: minimum - balance };
            const estimated = await rpc.estimateGas({ ...tx, from: wallet.address });
            const gasLimit = estimated * 12n / 10n + 1n;
            const fee = gasPrice * gasLimit;
            if (balance < fee + (tx.value || 0n)) return { shortfall: fee + (tx.value || 0n) - balance };
            const nonce = await rpc.getTransactionCount(wallet.address, 'pending');
            const { Transaction } = await import('ethers');
            const payload = await signer.signTransaction({ ...tx, nonce, gasLimit, gasPrice, chainId, type: 0 });
            return { payload, hash: Transaction.from(payload).hash.slice(2) };
        },
        async broadcast(signed) { await rpc.broadcastTransaction(signed.payload); },
        async receipt(hash, head) {
            const transactionHash = '0x' + hash;
            let receipt;
            try {
                receipt = await rpc.getTransactionReceipt(transactionHash);
            } catch (error) {
                if (!receiptRpc || error.code !== 'SERVER_ERROR' || error.response?.statusCode !== 403) throw error;
                receipt = await receiptRpc.getTransactionReceipt(transactionHash);
            }
            if (!receipt || head - receipt.blockNumber + 1 < settings.confirmations) return null;
            return {
                ok: receipt.status === 1,
                transfers: receipt.logs.filter(isTokenTransfer).map(evmTransfer),
            };
        },
        async balance(address) { return rpc.getBalance(address); },
    };
}

export function buildTronChain(settings) {
    const headers = settings.apiKey ? { 'TRON-PRO-API-KEY': settings.apiKey } : {};
    const tron = new TronWeb({ fullHost: settings.rpc, headers });
    async function request(path, body = {}) {
        const response = await fetch(settings.rpc + path, {
            method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body),
            signal: AbortSignal.timeout(12000), redirect: 'error',
        });
        if (!response.ok) throw new Error('tron_rpc_error');
        const result = await response.json();
        if (result.Error || result.code) throw new Error('tron_rpc_error');
        return result;
    }
    return {
        async head() {
            const block = await request('/walletsolidity/getnowblock');
            const height = block.block_header?.raw_data?.number;
            if (!Number.isSafeInteger(height)) throw new Error('invalid_tron_head');
            return height;
        },
        async scan(from, to, members) {
            if (!members.length || !settings.tokens.length) return [];
            const transfers = [];
            const enrolled = new Set(members);
            const contracts = new Set(settings.tokens.map(token => token.contract));
            for (let num = from; num <= to; num++) {
                const infos = await request('/walletsolidity/gettransactioninfobyblocknum', { num });
                if (!Array.isArray(infos)) throw new Error('invalid_tron_block_receipts');
                if (!infos.length) {
                    const block = await request('/walletsolidity/getblockbynum', { num });
                    if (block.block_header?.raw_data?.number !== num || block.transactions?.length) throw new Error('incomplete_tron_block');
                }
                for (const info of infos) {
                    transfers.push(...tronTransfers(info).filter(item => enrolled.has(item.address) && contracts.has(item.contract)));
                }
            }
            return transfers;
        },
        async prepare(wallet, key, target) {
            let transaction;
            if (target.contract) {
                const account = await request('/walletsolidity/getaccount', { address: wallet.address, visible: true });
                const balance = BigInt(account.balance ?? 0);
                const reserve = BigInt(settings.feeLimit) + BigInt(settings.bandwidthReserve);
                if (balance < reserve) return { shortfall: reserve - balance };
                const result = await tron.transactionBuilder.triggerSmartContract(
                    target.contract, 'transfer(address,uint256)', { feeLimit: settings.feeLimit },
                    [{ type: 'address', value: target.destination }, { type: 'uint256', value: target.units.toString() }], wallet.address,
                );
                if (!result.result?.result || !result.transaction) throw new Error('tron_trigger_rejected');
                transaction = result.transaction;
            } else {
                if (target.units > BigInt(Number.MAX_SAFE_INTEGER)) throw new Error('tron_native_amount_exceeds_safe_range');
                const account = await request('/walletsolidity/getaccount', { address: wallet.address, visible: true });
                const needed = target.units + BigInt(settings.bandwidthReserve);
                if (BigInt(account.balance ?? 0) < needed) return { shortfall: needed - BigInt(account.balance ?? 0) };
                transaction = await tron.transactionBuilder.sendTrx(target.destination, Number(target.units), wallet.address);
            }
            const payload = await tron.trx.sign(transaction, key.slice(2));
            return { payload, hash: payload.txID.toLowerCase() };
        },
        async broadcast(signed) {
            const result = await tron.trx.sendRawTransaction(signed.payload);
            if (!result.result && result.code !== 'DUP_TRANSACTION_ERROR') throw new Error('tron_broadcast_rejected');
        },
        async receipt(hash) {
            const info = await request('/walletsolidity/gettransactioninfobyid', { value: hash });
            if (!info.id || !info.blockNumber) return null;
            return { ok: info.result !== 'FAILED' && (!info.receipt?.result || info.receipt.result === 'SUCCESS'), transfers: tronTransfers(info) };
        },
        async balance(address) { return BigInt(await tron.trx.getBalance(address)); },
    };
}

export function depositEvent(network, token, transfer, confirmations) {
    return {
        type: 'deposit', network, token: token.token, contract: token.contract,
        address: transfer.address, transaction_hash: transfer.transaction_hash,
        transfer_index: transfer.transfer_index, amount: formatUnits(transfer.units, token.decimals).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''), confirmations,
    };
}
