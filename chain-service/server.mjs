import { timingSafeEqual } from 'node:crypto';
import { readFileSync, statSync } from 'node:fs';
import { createServer } from 'node:https';
import { pathToFileURL } from 'node:url';
import { Vault, addressFor, normalizeAddress, publicWallet } from './vault.mjs';
import { buildBepChain, buildTronChain } from './chains.mjs';
import { ChainWorker } from './worker.mjs';

const networks = ['TRC20', 'BEP20'];
const hashPattern = /^[0-9a-f]{64}$/;
const ownerPattern = /^[1-9][0-9]{0,17}$/;

export function secretFile(path) {
    if ((statSync(path).mode & 0o077) !== 0) throw new Error('secret_file_permissions');
    return readFileSync(path,'utf8').trim();
}

export function readSettings() {
    const raw = JSON.parse(readFileSync(process.env.CHAIN_SETTINGS,'utf8'));
    if (raw.mode !== 'testnet') throw new Error('only_testnets_supported');
    if (typeof raw.callback !== 'string' || !/^https?:\/\/127\.0\.0\.1:\d+\/api\/v1\/payments\/callback$/.test(raw.callback)) {
        throw new Error('callback_must_be_isolated_loopback');
    }

    for (const network of networks) {
        const conf = raw.networks[network];
        const url = new URL(conf.rpc);
        if (url.protocol !== 'https:' || url.username || url.password || url.pathname !== '/' || url.search || url.hash
            || (network === 'TRC20' && url.hostname !== 'nile.trongrid.io')) throw new Error('testnet_rpc_required');
        conf.rpc = url.origin;
        if (!Number.isSafeInteger(conf.confirmations) || conf.confirmations < 1 || conf.confirmations > 64) throw new Error('invalid_confirmations');
        if (conf.scanFrom !== undefined && (!Number.isSafeInteger(conf.scanFrom) || conf.scanFrom < 1)) throw new Error('invalid_starting_block');
        if (BigInt(conf.maxTopup) <= 0n) throw new Error('invalid_topup_limit');
        const tokens = new Set();
        const contracts = new Set();
        for (const token of conf.tokens) {
            token.contract = normalizeAddress(network, token.contract);
            if (!['USDT','USDC'].includes(token.token) || !Number.isInteger(token.decimals) || token.decimals < 0 || token.decimals > 18
                || tokens.has(token.token) || contracts.has(token.contract)) throw new Error('invalid_token_configuration');
            tokens.add(token.token);
            contracts.add(token.contract);
        }
    }
    return raw;
}

async function parseBody(request) {
    const chunks = [];
    let size = 0;
    for await (const chunk of request) {
        size += chunk.length;
        if (size > 4096) throw new Error('request_too_large');
        chunks.push(chunk);
    }
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
}

export function makeHandler(vault, worker, settings) {
    const expected = Buffer.from('Bearer ' + settings.token);
    const respond = (response, status, data) => {
        response.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' });
        response.end(JSON.stringify(data));
    };

    return async (request, response) => {
        const auth = Buffer.from(request.headers.authorization || '');
        if (auth.length !== expected.length || !timingSafeEqual(auth, expected)) return respond(response, 401, { error: 'unauthorized' });

        try {
            if (request.method === 'GET' && request.url === '/health') {
                const details = Object.fromEntries(networks.map(network => [network, {
                    gas_address: vault.address(network, 'platform:gas').address,
                    treasury_address: vault.address(network, 'platform:treasury').address,
                    next_block: vault.db.prepare('SELECT next_block FROM cursors WHERE network=?').get(network)?.next_block ?? null,
                }]));
                return respond(response, 200, { mode: 'testnet', networks: details });
            }
            if (request.method !== 'POST') return respond(response, 404, { error: 'not_found' });
            const data = await parseBody(request);
            const network = data.network;
            if (!networks.includes(network) || typeof data.reference !== 'string'
                || data.reference !== request.headers['idempotency-key']) throw new Error('invalid_request');

            if (request.url === '/addresses' || request.url === '/addresses/resolve') {
                const resolving = request.url === '/addresses/resolve';
                const prefix = resolving ? 'resolve-address' : 'address';
                if (typeof data.member_reference !== 'string' || !ownerPattern.test(data.member_reference)
                    || data.reference !== prefix + ':' + network + ':' + data.member_reference) throw new Error('invalid_owner');
                const owner = 'member:' + data.member_reference;
                if (!resolving) return respond(response, 200, publicWallet(vault.provision(network, owner)));

                const wallet = vault.address(network, owner);
                const requested = normalizeAddress(network, data.address);
                if (!wallet || wallet.address !== requested || addressFor(network, vault.decrypt(wallet)) !== requested) {
                    return respond(response, 404, { error: 'address_key_not_found' });
                }
                return respond(response, 200, publicWallet(wallet));
            }

            if (request.url === '/deposit-checks') {
                const address = normalizeAddress(network, data.address);
                const method = settings.networks[network].tokens.find(token => token.token === data.token && token.contract === data.contract);
                if (!/^deposit-check:[1-9]\d{0,17}$/.test(data.reference) || !method || !vault.memberWallets(network).includes(address)) {
                    throw new Error('invalid_deposit_check');
                }
                return respond(response, 202, { status: 'watching' });
            }

            if (request.url === '/sweeps') {
                const source = vault.byKey(data.key_reference);
                const treasury = vault.address(network, 'platform:treasury').address;
                const token = settings.networks[network].tokens.find(item => item.contract === data.contract && item.token === data.token);
                if (!source || source.network !== network || !source.owner.startsWith('member:')
                    || source.address !== normalizeAddress(network, data.source_address) || !token
                    || treasury !== normalizeAddress(network, data.address) || data.fee_payer !== 'platform'
                    || !/^sweep:[1-9]\d{0,17}:[1-9]\d{0,8}$/.test(data.reference)
                    || typeof data.source_transaction_hash !== 'string' || !hashPattern.test(data.source_transaction_hash)
                    || !Number.isSafeInteger(data.source_transfer_index) || data.source_transfer_index < 0
                    || typeof data.amount !== 'string' || !/^\d{1,14}(?:\.\d{1,18})?$/.test(data.amount)
                    || !/[1-9]/.test(data.amount)) throw new Error('invalid_sweep');

                const [whole, fraction = ''] = data.amount.split('.');
                const amount = (whole.replace(/^0+(?=\d)/, '') + (fraction ? '.' + fraction : '')).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
                worker.approve({
                    reference: data.reference, network, token: token.token, contract: token.contract,
                    key_reference: source.key_reference, source_address: source.address, address: treasury,
                    source_transaction_hash: data.source_transaction_hash, source_transfer_index: data.source_transfer_index, amount,
                });
                return respond(response, 202, { status: 'queued' });
            }
            return respond(response, 404, { error: 'not_found' });
        } catch (error) {
            const messages = new Set(['sweep_reference_conflict','transfer_already_reserved','sweep_does_not_match_credited_transfer']);
            return respond(response, messages.has(error.message) ? 409 : 422, { error: messages.has(error.message) ? error.message : 'request_rejected' });
        }
    };
}

async function main() {
    const settings = readSettings();
    settings.token = secretFile(process.env.CHAIN_TOKEN_FILE);
    settings.webhookSecret = secretFile(process.env.CHAIN_WEBHOOK_FILE);
    if (settings.token.length < 32 || settings.webhookSecret.length < 32) throw new Error('weak_service_secret');
    const vault = new Vault(process.env.CHAIN_DATABASE, Buffer.from(secretFile(process.env.CHAIN_MASTER_FILE),'base64'));
    for (const network of networks) {
        vault.provision(network, 'platform:gas');
        vault.provision(network, 'platform:treasury');
    }
    const chains = { BEP20: buildBepChain(settings.networks.BEP20), TRC20: buildTronChain(settings.networks.TRC20) };
    const worker = new ChainWorker(vault, chains, settings);
    const server = createServer({ key: readFileSync(process.env.CHAIN_TLS_KEY), cert: readFileSync(process.env.CHAIN_TLS_CERT) },
        makeHandler(vault, worker, settings));
    server.requestTimeout = 12000;
    server.headersTimeout = 8000;
    server.listen(Number(process.env.CHAIN_PORT || '8731'), '127.0.0.1');

    async function tick() {
        for (const network of networks) {
            try { await worker.scan(network); } catch { console.error(network, 'scan deferred'); }
            try { await worker.sweep(network); } catch { console.error(network, 'sweep deferred'); }
        }
        await worker.deliver();
        setTimeout(tick, 3500);
    }
    await tick();
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch(error => {
        console.error(error.message === 'only_testnets_supported' ? error.message : 'chain service could not start');
        process.exitCode = 1;
    });
}
