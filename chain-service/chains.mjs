import { Contract, FetchRequest, Interface, JsonRpcProvider, Transaction, Wallet, formatUnits } from 'ethers';
import { TronWeb } from 'tronweb';
import { normalizeAddress } from './vault.mjs';

const tokenAbi = ['function balanceOf(address) view returns (uint256)', 'function transfer(address,uint256) returns (bool)', 'event Transfer(address indexed from,address indexed to,uint256 value)'];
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
const remaining = (limit = 0, used = 0) => BigInt(Math.max(0, limit - used));
const lower = (a, b) => a < b ? a : b;

function tronBandwidth(transaction) {
    const rawBytes = transaction.raw_data_hex.length / 2;
    const lengthBytes = Math.ceil(Math.log2(rawBytes + 1) / 7);
    return BigInt(1 + lengthBytes + rawBytes + 67 + 64);
}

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
            let balance = await rpc.getBalance(wallet.address, confirmedBlock);
            const automatic = target.contract && target.fundFees;
            if (automatic) {
                const current = await rpc.getBalance(wallet.address, 'latest');
                if (current > balance) return { waitForBalance: true };
                balance = current;
            }
            const minimum = gasPrice * 21000n + (tx.value || 0n);
            if (!automatic && balance < minimum) return { shortfall: minimum - balance };
            // A zero fee price is for simulation only, so the RPC can estimate an unfunded token wallet.
            const estimated = await rpc.estimateGas({ ...tx, from: wallet.address, ...(automatic ? { gasPrice: 0n } : {}) });
            if (automatic && balance < estimated * gasPrice) return { shortfall: estimated * gasPrice - balance };
            const paddedLimit = estimated * 12n / 10n + 1n;
            const gasLimit = automatic ? lower(paddedLimit, balance / gasPrice) : paddedLimit;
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
        async tokenBalance(contract, address) { return new Contract(contract, tokenAbi, rpc).balanceOf(address); },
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

    async function sweepFee(wallet, target, signed) {
        const address = { address: wallet.address, visible: true };
        const parameter = TronWeb.address.toHex(target.destination).slice(2).padStart(64, '0') + target.units.toString(16).padStart(64, '0');
        const [simulation, resources, fees, settled, latest] = await Promise.all([
            request('/wallet/triggerconstantcontract', { owner_address: wallet.address, contract_address: target.contract,
                function_selector: 'transfer(address,uint256)', parameter, visible: true }),
            request('/wallet/getaccountresource', address), request('/wallet/getchainparameters'),
            request('/walletsolidity/getaccount', address), request('/wallet/getaccount', address),
        ]);
        const price = key => fees.chainParameter?.find(item => item.key === key)?.value;
        const energyPrice = price('getEnergyFee');
        const bandwidthPrice = price('getTransactionFee');
        if (!simulation.result?.result || !Number.isSafeInteger(simulation.energy_used) || simulation.energy_used <= 0
            || simulation.transaction?.ret?.some(item => item.ret === 'FAILED') || simulation.constant_result?.some(value => /^0{64}$/.test(value))
            || !Number.isSafeInteger(energyPrice) || energyPrice <= 0 || !Number.isSafeInteger(bandwidthPrice) || bandwidthPrice <= 0) {
            throw new Error('tron_sweep_fee_unavailable');
        }
        const energy = remaining(simulation.energy_used, Number(remaining(resources.EnergyLimit, resources.EnergyUsed)));
        const energyCost = energy * BigInt(energyPrice);
        if (energyCost > BigInt(settings.feeLimit)) throw new Error('tron_sweep_fee_limit');
        const size = tronBandwidth(signed);
        const bandwidthCovered = remaining(resources.NetLimit, resources.NetUsed) >= size
            || remaining(resources.freeNetLimit, resources.freeNetUsed) >= size;
        const required = energyCost + (bandwidthCovered ? 0n : size * BigInt(bandwidthPrice));
        const balance = BigInt(settled.balance ?? 0);
        const current = BigInt(latest.balance ?? 0);
        if (current > balance && required > balance) return { waitForBalance: true };
        if (required > lower(balance, current)) return { shortfall: required - lower(balance, current) };
        return null;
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
                if (!target.fundFees) {
                    const account = await request('/walletsolidity/getaccount', { address: wallet.address, visible: true });
                    const balance = BigInt(account.balance ?? 0);
                    const reserve = BigInt(settings.feeLimit) + BigInt(settings.bandwidthReserve);
                    if (balance < reserve) return { shortfall: reserve - balance };
                }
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
            if (target.contract && target.fundFees) {
                const shortfall = await sweepFee(wallet, target, payload);
                if (shortfall) return shortfall;
            }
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
        async tokenBalance(contract, address) {
            const result = await request('/wallet/triggerconstantcontract', {
                contract_address: contract, owner_address: address, function_selector: 'balanceOf(address)',
                parameter: TronWeb.address.toHex(address).slice(2).padStart(64, '0'), visible: true,
            });
            const value = result.constant_result?.[0];
            if (!result.result?.result || result.transaction?.ret?.some(item => item.ret === 'FAILED') || !/^[0-9a-f]{64}$/i.test(value ?? '')) {
                throw new Error('tron_token_balance_unavailable');
            }
            return BigInt('0x' + value);
        },
    };
}

export function depositEvent(network, token, transfer, confirmations) {
    return {
        type: 'deposit', network, token: token.token, contract: token.contract,
        address: transfer.address, transaction_hash: transfer.transaction_hash,
        transfer_index: transfer.transfer_index, amount: formatUnits(transfer.units, token.decimals).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''), confirmations,
    };
}
