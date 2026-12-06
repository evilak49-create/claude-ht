import { timingSafeEqual } from 'node:crypto';
import { readFileSync, statSync } from 'node:fs';
import { createServer } from 'node:https';
import { pathToFileURL } from 'node:url';
import { Vault, addressFor, normalizeAddress, publicWallet } from './vault.mjs';
import { buildBepChain, buildTronChain } from './chains.mjs';
import { ChainWorker } from './worker.mjs';
import { ChainPayouts } from './payouts.mjs';
import { SweepFunding } from './sweep-funding.mjs';
import { formatUnits, parseUnits } from 'ethers';

const networks = ['TRC20', 'BEP20'];
const hashPattern = /^[0-9a-f]{64}$/;
const ownerPattern = /^[1-9][0-9]{0,17}$/;
const mainnetUsdt = {
    TRC20: { contract: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', decimals: 6 },
    BEP20: { contract: '0x55d398326f99059ff775485246999027b3197955', decimals: 18 },
};

export function secretFile(path) {
    if ((statSync(path).mode & 0o077) !== 0) throw new Error('secret_file_permissions');
    return readFileSync(path,'utf8').trim();
}

export function readSettings() {
    const raw = JSON.parse(readFileSync(process.env.CHAIN_SETTINGS,'utf8'));
    const mainnet = raw.mode === 'mainnet';
    if (mainnet ? process.env.CHAIN_MODE !== 'mainnet' : raw.mode !== 'testnet' || process.env.CHAIN_MODE === 'mainnet') {
        throw new Error('chain_mode_mismatch');
    }
    const callback = new URL(raw.callback);
    if (mainnet && (callback.protocol !== 'https:' || callback.origin !== process.env.CHAIN_CALLBACK_ORIGIN
        || callback.pathname !== '/api/v1/payments/callback' || callback.username || callback.password || callback.search || callback.hash)) {
        throw new Error('invalid_mainnet_callback');
    }
    if (!mainnet && !/^https?:\/\/127\.0\.0\.1:\d+\/api\/v1\/payments\/callback$/.test(raw.callback)) {
        throw new Error('callback_must_be_isolated_loopback');
    }

    for (const network of networks) {
        const conf = raw.networks[network];
        const url = new URL(conf.rpc);
        const tronHosts = mainnet ? ['api.trongrid.io', 'tron-rpc.publicnode.com'] : ['nile.trongrid.io'];
        if (url.protocol !== 'https:' || url.username || url.password || url.pathname !== '/' || url.search || url.hash
            || (network === 'TRC20' && !tronHosts.includes(url.hostname))) {
            throw new Error('invalid_rpc');
        }
        conf.rpc = url.origin;
        if (network === 'BEP20' && (mainnet || conf.receiptRpc)) {
            const receiptUrl = new URL(conf.receiptRpc ?? 'https://bsc-dataseed.bnbchain.org');
            if (receiptUrl.protocol !== 'https:' || receiptUrl.username || receiptUrl.password || receiptUrl.pathname !== '/'
                || receiptUrl.search || receiptUrl.hash) throw new Error('invalid_bep20_receipt_rpc');
            conf.receiptRpc = receiptUrl.origin;
        }
        if (!Number.isSafeInteger(conf.confirmations) || conf.confirmations < 1 || conf.confirmations > 64) throw new Error('invalid_confirmations');
        if (conf.scanFrom !== undefined && (!Number.isSafeInteger(conf.scanFrom) || conf.scanFrom < 1)) throw new Error('invalid_starting_block');
        const tokens = new Set();
        const contracts = new Set();
        for (const token of conf.tokens) {
            token.contract = normalizeAddress(network, token.contract);
            if (!['USDT','USDC'].includes(token.token) || !Number.isInteger(token.decimals) || token.decimals < 0 || token.decimals > 18
                || tokens.has(token.token) || contracts.has(token.contract)) throw new Error('invalid_token_configuration');
            tokens.add(token.token);
            contracts.add(token.contract);
        }
        if (mainnet && (conf.tokens.length !== 1 || conf.tokens[0].token !== 'USDT'
            || conf.tokens[0].contract !== mainnetUsdt[network].contract || conf.tokens[0].decimals !== mainnetUsdt[network].decimals)) {
            throw new Error('invalid_mainnet_token');
        }
    }
    return raw;
}

async function parseBody(request) {
    const chunks = [];
    let size = 0;
    for await (const chunk of request) {
        size += chunk.length;
        if (size > (request.url === '/sweeps' ? 2 * 1024 * 1024 : 4096)) throw new Error('request_too_large');
        chunks.push(chunk);
    }
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
}

function sweepCredit(data) {
    if (!data || typeof data.source_transaction_hash !== 'string' || !hashPattern.test(data.source_transaction_hash)
        || !Number.isSafeInteger(data.source_transfer_index) || data.source_transfer_index < 0
        || typeof data.amount !== 'string' || !/^\d{1,14}(?:\.\d{1,18})?$/.test(data.amount) || !/[1-9]/.test(data.amount)) {
        throw new Error('invalid_sweep_credit');
    }
    const [whole, fraction = ''] = data.amount.split('.');
    const amount = (whole.replace(/^0+(?=\d)/, '') + (fraction ? '.' + fraction : '')).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    return { source_transaction_hash: data.source_transaction_hash, source_transfer_index: data.source_transfer_index, amount };
}

export function makeHandler(vault, worker, settings, payouts = null) {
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
                return respond(response, 200, {
                    mode: settings.mode ?? 'testnet', networks: details,
                    split_payouts: Boolean(payouts), payout_key_edit: Boolean(payouts), sweep_funding: Boolean(worker.funding),
                });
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
                const memberCheck = /^deposit-check:[1-9]\d{0,17}$/.test(data.reference) && data.transaction_hash === undefined;
                const operatorCheck = /^deposit-verify:[1-9]\d{0,17}:\d{1,12}$/.test(data.reference)
                    && typeof data.transaction_hash === 'string' && hashPattern.test(data.transaction_hash);
                if ((!memberCheck && !operatorCheck) || !method || !vault.memberWallets(network).includes(address)) {
                    throw new Error('invalid_deposit_check');
                }
                if (operatorCheck) {
                    try {
                        const matched = await worker.verifyDeposit(network, method, address, data.transaction_hash);
                        return respond(response, 202, { status: matched ? 'confirmed' : 'watching' });
                    } catch {
                        return respond(response, 503, { error: 'chain_lookup_unavailable' });
                    }
                }
                return respond(response, 202, { status: 'watching' });
            }

            if (worker.funding && ['/sweep-funding/authorize', '/sweep-funding/status'].includes(request.url)) {
                if (!/^sweep-batch:[1-9]\d{0,17}$/.test(data.reference)) throw new Error('invalid_sweep_funding');
                if (request.url.endsWith('/status')) {
                    return respond(response, 200, { jobs: worker.funding.status(data.reference, network) });
                }
                try {
                    worker.funding.authorize(data);
                    return respond(response, 202, { status: 'authorized' });
                } catch (error) {
                    const invalid = ['invalid_address', 'invalid_sweep_funding', 'invalid_payout_source', 'payout_key_invalid', 'payout_key_mismatch'];
                    return respond(response, invalid.includes(error.message) ? 422 : 503,
                        { error: invalid.includes(error.message) ? error.message : 'sweep_authorization_unknown' });
                }
            }

            if (request.url === '/sweeps') {
                const source = vault.byKey(data.key_reference);
                const treasury = vault.address(network, 'platform:treasury').address;
                const token = settings.networks[network].tokens.find(item => item.contract === data.contract && item.token === data.token);
                const funding = data.fee_payer === 'payout_account' && worker.funding?.batch(data.funding_batch, network);
                const validFunding = funding && funding.token === data.token && funding.destination === treasury;
                if (!source || source.network !== network || !source.owner.startsWith('member:')
                    || source.address !== normalizeAddress(network, data.source_address) || !token
                    || treasury !== normalizeAddress(network, data.address) || (data.fee_payer !== 'platform' && !validFunding)
                    || !/^sweep:[1-9]\d{0,17}:[1-9]\d{0,8}$/.test(data.reference)) throw new Error('invalid_sweep');

                let details;
                if (data.credits !== undefined) {
                    if (!validFunding || !Array.isArray(data.credits) || data.credits.length === 0) throw new Error('invalid_sweep_group');
                    const credits = data.credits.map(sweepCredit);
                    const distinct = new Set(credits.map(credit => credit.source_transaction_hash + ':' + credit.source_transfer_index));
                    if (distinct.size !== credits.length) throw new Error('duplicate_sweep_credit');
                    const units = credits.reduce((total, credit) => total + parseUnits(credit.amount, token.decimals), 0n);
                    details = { credits, amount: formatUnits(units, token.decimals) };
                } else {
                    details = sweepCredit(data);
                }
                const status = worker.approve({
                    reference: data.reference, network, token: token.token, contract: token.contract,
                    key_reference: source.key_reference, source_address: source.address, address: treasury,
                    ...details,
                    ...(validFunding && { funding_batch: funding.reference }),
                });
                return respond(response, 202, { status });
            }
            if (payouts && ['/payout-keys', '/payout-keys/replace', '/payouts/authorize'].includes(request.url)) {
                try {
                    if (request.url !== '/payouts/authorize') {
                        return respond(response, 200, payouts.enroll(data, { replace: request.url === '/payout-keys/replace' }));
                    }
                    await payouts.authorize(data);
                    return respond(response, 202, { status: 'queued' });
                } catch (error) {
                    const invalid = new Set(['invalid_address', 'invalid_payout_key', 'invalid_payout', 'invalid_payout_source',
                        'payout_source_reserved', 'payout_key_not_found', 'payout_key_invalid', 'payout_key_mismatch', 'payout_source_busy',
                        'payout_signing_unavailable', 'payout_fee_balance']);
                    const conflict = new Set(['payout_key_conflict', 'payout_reference_conflict']);
                    const code = invalid.has(error.message) ? 422 : conflict.has(error.message) ? 409 : 503;
                    return respond(response, code, { error: code === 503 ? 'payout_state_unknown' : error.message });
                }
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
    if (process.env.CHAIN_TRON_API_KEY_FILE && new URL(settings.networks.TRC20.rpc).hostname.endsWith('.trongrid.io')) {
        settings.networks.TRC20.apiKey = secretFile(process.env.CHAIN_TRON_API_KEY_FILE);
    }
    settings.token = secretFile(process.env.CHAIN_TOKEN_FILE);
    settings.webhookSecret = secretFile(process.env.CHAIN_WEBHOOK_FILE);
    if (settings.token.length < 32 || settings.webhookSecret.length < 32) throw new Error('weak_service_secret');
    const vault = new Vault(process.env.CHAIN_DATABASE, Buffer.from(secretFile(process.env.CHAIN_MASTER_FILE),'base64'));
    vault.bindMode(settings.mode);
    for (const network of networks) {
        vault.provision(network, 'platform:gas');
        vault.provision(network, 'platform:treasury');
    }
    const chains = {
        BEP20: buildBepChain(settings.networks.BEP20, settings.mode === 'mainnet' ? 56 : 97),
        TRC20: buildTronChain(settings.networks.TRC20),
    };
    if (settings.mode === 'mainnet') {
        await Promise.all(Object.values(chains).map(chain => chain.head()));
    }
    const payouts = new ChainPayouts(vault, chains, settings);
    const funding = new SweepFunding(vault, payouts, settings);
    const worker = new ChainWorker(vault, chains, settings, fetch, funding);
    const server = createServer({ key: readFileSync(process.env.CHAIN_TLS_KEY), cert: readFileSync(process.env.CHAIN_TLS_CERT) },
        makeHandler(vault, worker, settings, payouts));
    server.requestTimeout = 12000;
    server.headersTimeout = 8000;
    server.listen(Number(process.env.CHAIN_PORT || '8731'), '127.0.0.1');

    async function tick() {
        funding.purgeExpired();
        for (const network of networks) {
            try { await worker.scan(network); } catch { console.error(network, 'scan deferred'); }
            try { await worker.sweep(network); } catch { console.error(network, 'sweep deferred'); }
            try { await payouts.tick(network); } catch { console.error(network, 'payout deferred'); }
        }
        await worker.deliver();
        setTimeout(tick, 3500);
    }
    await tick();
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch(error => {
        const safe = ['chain_mode_mismatch', 'invalid_mainnet_callback', 'invalid_mainnet_token', 'vault_mode_mismatch', 'wrong_chain'];
        console.error(safe.includes(error.message) ? error.message : 'chain service could not start');
        process.exitCode = 1;
    });
}
