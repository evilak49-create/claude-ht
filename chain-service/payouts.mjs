import { createCipheriv, createDecipheriv, randomBytes, timingSafeEqual } from 'node:crypto';
import { addressFor, normalizeAddress } from './vault.mjs';

export class ChainPayouts {
    constructor(vault, chains, settings) {
        this.vault = vault;
        this.chains = chains;
        this.settings = settings;
        this.preparing = new Set();
        vault.db.exec(`
            CREATE TABLE IF NOT EXISTS payout_keys (
                network TEXT NOT NULL, source TEXT NOT NULL, encrypted_prefix TEXT NOT NULL,
                PRIMARY KEY(network, source)
            );
            CREATE TABLE IF NOT EXISTS payouts (
                reference TEXT PRIMARY KEY, network TEXT NOT NULL, source TEXT NOT NULL, body TEXT NOT NULL,
                state TEXT NOT NULL DEFAULT 'pending', due_at INTEGER NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX IF NOT EXISTS payout_pending_source ON payouts(network, source) WHERE state = 'pending';
        `);
    }

    enroll({ network, address, reference, key_prefix: prefix }, { replace = false } = {}) {
        const source = normalizeAddress(network, address);
        if (typeof prefix !== 'string' || !prefix.length || reference !== `payout-key:${network}:${source}`) {
            throw new Error('invalid_payout_key');
        }
        if (this.vault.db.prepare('SELECT 1 FROM wallets WHERE network=? AND address=?').get(network, source)) {
            throw new Error('payout_source_reserved');
        }
        this.vault.atomic(() => {
            const existing = this.prefix(network, source);
            const normalized = prefix.toLowerCase();
            if (existing !== null) {
                const stored = Buffer.from(existing);
                const incoming = Buffer.from(normalized);
                if (stored.length === incoming.length && timingSafeEqual(stored, incoming)) return;
                if (!replace) throw new Error('payout_key_conflict');
            } else if (replace) {
                throw new Error('payout_key_not_found');
            }
            const iv = randomBytes(12);
            const cipher = createCipheriv('aes-256-gcm', this.vault.masterKey, iv);
            cipher.setAAD(this.keyContext(network, source));
            const encrypted = Buffer.concat([cipher.update(normalized, 'utf8'), cipher.final()]);
            const data = [iv, cipher.getAuthTag(), encrypted].map(part => part.toString('base64url')).join('.');
            this.vault.db.prepare(`
                INSERT INTO payout_keys(network,source,encrypted_prefix) VALUES (?,?,?)
                ON CONFLICT(network,source) DO UPDATE SET encrypted_prefix=excluded.encrypted_prefix
            `).run(network, source, data);
        });
        return { key_reference: reference };
    }

    keyContext(network, source) {
        return Buffer.from(JSON.stringify(['payout-key', network, source]));
    }

    prefix(network, source) {
        const row = this.vault.db.prepare('SELECT encrypted_prefix FROM payout_keys WHERE network=? AND source=?').get(network, source);
        if (!row) return null;
        const [iv, tag, encrypted] = row.encrypted_prefix.split('.').map(value => Buffer.from(value, 'base64url'));
        const decipher = createDecipheriv('aes-256-gcm', this.vault.masterKey, iv);
        decipher.setAAD(this.keyContext(network, source));
        decipher.setAuthTag(tag);
        return Buffer.concat([decipher.update(encrypted), decipher.final()]).toString('utf8');
    }

    completeKey(network, source, suffix) {
        const prefix = this.prefix(network, source);
        if (!prefix) throw new Error('invalid_payout_source');
        if (typeof suffix !== 'string' || !suffix.length) throw new Error('payout_key_invalid');
        const digits = (prefix + suffix.toLowerCase()).replace(/^0x/, '');
        if (!/^[0-9a-f]{64}$/.test(digits)) throw new Error('payout_key_invalid');
        const key = '0x' + digits;
        let derived;
        try { derived = addressFor(network, key); } catch { throw new Error('payout_key_invalid'); }
        if (derived !== source) throw new Error('payout_key_mismatch');
        return key;
    }

    sourceBusy(network, source) {
        return this.preparing.has(network + ':' + source)
            || Boolean(this.vault.db.prepare("SELECT 1 FROM payouts WHERE network=? AND source=? AND state IN ('pending','verify')").get(network, source))
            || Boolean(this.sweepFunding?.sourceBusy(network, source));
    }

    async authorize(data) {
        const { network, token, reference, amount_cents: amount, key_suffix: suffix } = data;
        const method = this.settings.networks[network]?.tokens.find(item => item.token === token);
        if (token !== 'USDT' || !method || method.decimals < 2 || !/^withdrawal:[1-9]\d{0,17}$/.test(reference)
            || !Number.isSafeInteger(amount) || amount < 1 || amount > 999_999_999_999
            || typeof suffix !== 'string' || !suffix.length) throw new Error('invalid_payout');
        const source = normalizeAddress(network, data.source_address);
        const address = normalizeAddress(network, data.address);
        if (source === address) throw new Error('invalid_payout_source');
        const key = this.completeKey(network, source, suffix);
        const body = JSON.stringify({ network, token, amount, source, address, contract: method.contract, decimals: method.decimals });
        const old = this.vault.db.prepare('SELECT body FROM payouts WHERE reference=?').get(reference);
        if (old) {
            if (old.body !== body) throw new Error('payout_reference_conflict');
            return;
        }
        const sender = network + ':' + source;
        if (this.sourceBusy(network, source)) {
            throw new Error('payout_source_busy');
        }
        this.preparing.add(sender);
        try {
            let signed;
            try {
                signed = await this.chains[network].prepare({ address: source }, key, {
                    contract: method.contract, destination: address, units: this.units(amount, method.decimals),
                });
            } catch {
                throw new Error('payout_signing_unavailable');
            }
            if (!signed.payload) throw new Error('payout_fee_balance');
            this.vault.atomic(() => {
                this.vault.db.prepare('INSERT INTO payouts(reference,network,source,body) VALUES (?,?,?,?)').run(reference, network, source, body);
                this.vault.db.prepare('INSERT INTO signed_transactions(reference,network,hash,payload) VALUES (?,?,?,?)')
                    .run(reference, network, signed.hash, JSON.stringify(signed.payload));
            });
        } finally {
            this.preparing.delete(sender);
        }
    }

    units(amount, decimals) {
        return BigInt(amount) * 10n ** BigInt(decimals - 2);
    }

    async tick(network) {
        const now = Date.now();
        const job = this.vault.db.prepare(`
            SELECT payouts.*, signed_transactions.hash, signed_transactions.payload FROM payouts
            JOIN signed_transactions USING(reference) WHERE payouts.network=? AND payouts.state='pending'
            AND payouts.due_at<=? ORDER BY payouts.due_at, payouts.rowid LIMIT 1
        `).get(network, now);
        if (!job) return;
        const claim = this.vault.db.prepare('UPDATE payouts SET due_at=? WHERE reference=? AND due_at<=?')
            .run(now + 15000, job.reference, now);
        if (!claim.changes) return;
        const chain = this.chains[network];
        const receipt = await chain.receipt(job.hash, await chain.head());
        if (!receipt) {
            await chain.broadcast({ payload: JSON.parse(job.payload), hash: job.hash });
            return;
        }
        const { source, address, contract, decimals, token, amount } = JSON.parse(job.body);
        const completed = receipt.ok && receipt.transfers.some(transfer => transfer.source === source
            && transfer.address === address && transfer.contract === contract && transfer.units === this.units(amount, decimals));
        if (receipt.ok && !completed) {
            this.vault.db.prepare("UPDATE payouts SET state='verify' WHERE reference=?").run(job.reference);
            return;
        }
        const status = completed ? 'completed' : 'failed';
        this.vault.atomic(() => {
            this.vault.notify(job.reference, {
                type: 'payout', reference: job.reference, network, token, address, amount_cents: amount, status,
                transaction_hash: job.hash, ...(!completed && { failure_reason: '链上交易执行失败' }),
            });
            this.vault.db.prepare('UPDATE payouts SET state=? WHERE reference=?').run(status, job.reference);
        });
    }
}
