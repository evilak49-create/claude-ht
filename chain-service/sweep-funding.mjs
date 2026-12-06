import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { normalizeAddress } from './vault.mjs';

export class SweepFunding {
    constructor(vault, payouts, settings) {
        this.vault = vault;
        this.payouts = payouts;
        this.settings = settings;
        payouts.sweepFunding = this;
        vault.db.exec(`
            CREATE TABLE IF NOT EXISTS sweep_funding (
                reference TEXT PRIMARY KEY, network TEXT NOT NULL, token TEXT NOT NULL, source TEXT NOT NULL,
                destination TEXT NOT NULL, encrypted_suffix TEXT, expires_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS sweep_fees (
                job TEXT PRIMARY KEY, network TEXT NOT NULL, source TEXT NOT NULL,
                stage TEXT NOT NULL, hash TEXT, payload TEXT, amount TEXT
            );
            CREATE UNIQUE INDEX IF NOT EXISTS sweep_fee_pending_source ON sweep_fees(network,source)
                WHERE stage IN ('confirming','verify');
            CREATE INDEX IF NOT EXISTS sweep_jobs_source ON jobs(network,json_extract(body,'$.source_address'),state);
        `);
        if (!vault.db.prepare('PRAGMA table_info(sweep_fees)').all().some(column => column.name === 'amount')) {
            vault.db.exec('ALTER TABLE sweep_fees ADD COLUMN amount TEXT');
        }
    }

    authorize(data) {
        const { reference, network, token, key_suffix: suffix } = data;
        const source = normalizeAddress(network, data.source_address);
        const destination = normalizeAddress(network, data.address);
        if (!/^sweep-batch:[1-9]\d{0,17}$/.test(reference) || source === destination
            || destination !== this.vault.address(network, 'platform:treasury').address
            || !this.settings.networks[network].tokens.some(method => method.token === token)) {
            throw new Error('invalid_sweep_funding');
        }
        this.payouts.completeKey(network, source, suffix);
        const old = this.batch(reference, network);
        if (old && (old.token !== token || old.source !== source || old.destination !== destination)) {
            throw new Error('invalid_sweep_funding');
        }
        const iv = randomBytes(12);
        const cipher = createCipheriv('aes-256-gcm', this.vault.masterKey, iv);
        cipher.setAAD(Buffer.from(reference));
        const encrypted = [iv, Buffer.concat([cipher.update(suffix, 'utf8'), cipher.final()]), cipher.getAuthTag()]
            .map(part => part.toString('base64url')).join('.');
        this.vault.db.prepare(`INSERT INTO sweep_funding VALUES (?,?,?,?,?,?,?)
            ON CONFLICT(reference) DO UPDATE SET encrypted_suffix=excluded.encrypted_suffix,expires_at=excluded.expires_at`)
            .run(reference, network, token, source, destination, encrypted, Date.now() + 60 * 60 * 1000);
    }

    batch(reference, network) {
        return this.vault.db.prepare('SELECT * FROM sweep_funding WHERE reference=? AND network=?').get(reference, network);
    }

    status(reference, network) {
        return this.vault.db.prepare(`SELECT jobs.reference, jobs.state, jobs.last_error, jobs.signed_amount, sweep_fees.stage,
            CASE WHEN sweep_fees.stage <> 'ready' THEN sweep_fees.hash END AS fee_hash,
            signed_transactions.hash AS token_hash FROM jobs LEFT JOIN sweep_fees ON sweep_fees.job=jobs.reference
            LEFT JOIN signed_transactions ON signed_transactions.reference=jobs.reference || ':token'
            WHERE jobs.network=? AND json_extract(jobs.body, '$.funding_batch')=?`)
            .all(network, reference);
    }

    sourceBusy(network, source) {
        return Boolean(this.vault.db.prepare("SELECT 1 FROM sweep_fees WHERE network=? AND source=? AND stage IN ('ready','confirming','verify')")
            .get(network, source));
    }

    addressBusy(network, address, job) {
        return Boolean(this.vault.db.prepare(`SELECT 1 FROM jobs LEFT JOIN sweep_fees ON sweep_fees.job=jobs.reference
            LEFT JOIN signed_transactions ON signed_transactions.reference=jobs.reference || ':token'
            WHERE jobs.network=? AND json_extract(jobs.body,'$.source_address')=? AND jobs.reference<>?
              AND jobs.state IN ('pending','waiting_fee','verify')
              AND (sweep_fees.stage IN ('ready','confirming','verify') OR signed_transactions.hash IS NOT NULL) LIMIT 1`)
            .get(network, address, job));
    }

    discardUnsentFee(job) {
        this.vault.db.prepare("DELETE FROM sweep_fees WHERE job=? AND stage='ready'").run(job);
    }

    feePending(job) {
        return Boolean(this.vault.db.prepare("SELECT 1 FROM sweep_fees WHERE job=? AND stage='confirming'").get(job));
    }

    purgeExpired() {
        this.vault.db.prepare('UPDATE sweep_funding SET encrypted_suffix=NULL WHERE expires_at<=? AND encrypted_suffix IS NOT NULL').run(Date.now());
    }

    async fund(chain, job, body, units, head) {
        const batch = this.batch(body.funding_batch, body.network);
        const previous = this.vault.db.prepare('SELECT * FROM sweep_fees WHERE job=?').get(job.reference);
        const record = (stage, signed = {}) => this.vault.db.prepare(`INSERT INTO sweep_fees(job,network,source,stage,hash,payload,amount) VALUES (?,?,?,?,?,?,?)
            ON CONFLICT(job) DO UPDATE SET stage=excluded.stage,hash=excluded.hash,payload=excluded.payload,amount=excluded.amount`)
            .run(job.reference, body.network, batch.source, stage, signed.hash ?? null, signed.payload ? JSON.stringify(signed.payload) : null, signed.amount ?? null);

        if (previous?.stage === 'ready') {
            const payload = JSON.parse(previous.payload);
            if (previous.amount === units?.toString() && (!payload.raw_data?.expiration || payload.raw_data.expiration > Date.now())) {
                // Mark the first broadcast before submitting, so a crash can only resend the same transaction.
                record('confirming', { hash: previous.hash, payload, amount: previous.amount });
                try { await chain.broadcast({ hash: previous.hash, payload }); } catch { /* Reconcile the saved hash. */ }
                return 'waiting';
            }
            this.discardUnsentFee(job.reference);
        }

        if (['confirming', 'verify'].includes(previous?.stage)) {
            const receipt = await chain.receipt(previous.hash, head);
            if (receipt) {
                record(receipt.ok ? 'funded' : 'failed', { hash: previous.hash });
                return receipt.ok ? 'funded' : 'failed';
            }
            if (previous.stage === 'verify') return 'verify';
            const payload = JSON.parse(previous.payload);
            if (payload.raw_data?.expiration && payload.raw_data.expiration <= Date.now()) {
                if (payload.raw_data.expiration <= Date.now() - 5 * 60 * 1000) {
                    record('verify', { hash: previous.hash });
                    return 'verify';
                }
                return 'waiting';
            }
            try {
                await chain.broadcast({ hash: previous.hash, payload });
            } catch {
                // Retry the persisted transaction and hash if the broadcast outcome is uncertain.
            }
            return 'waiting';
        }
        if (previous?.stage === 'topup_shortfall') return 'verify';
        if (previous?.stage === 'funded') {
            // Keep the earlier payment visible and prevent repeated top-ups for the same deposit attempt.
            record('topup_shortfall', { hash: previous.hash });
            return 'verify';
        }
        if (!batch.encrypted_suffix || batch.expires_at <= Date.now()) {
            record('authorization_expired');
            return 'waiting';
        }
        if (this.payouts.sourceBusy(body.network, batch.source)) {
            record('source_busy');
            return 'waiting';
        }
        const sender = body.network + ':' + batch.source;
        this.payouts.preparing.add(sender);
        try {
            const [iv, encrypted, tag] = batch.encrypted_suffix.split('.').map(part => Buffer.from(part, 'base64url'));
            const decipher = createDecipheriv('aes-256-gcm', this.vault.masterKey, iv);
            decipher.setAAD(Buffer.from(batch.reference));
            decipher.setAuthTag(tag);
            const suffix = Buffer.concat([decipher.update(encrypted), decipher.final()]).toString('utf8');
            const key = this.payouts.completeKey(body.network, batch.source, suffix);
            const signed = await chain.prepare({ address: batch.source }, key, { destination: body.source_address, units });
            if (!signed.payload) {
                record('fee_balance_low');
                return 'waiting';
            }
            record('ready', { ...signed, amount: units.toString() });
        } catch {
            record('fee_sign_unavailable');
            return 'waiting';
        } finally {
            this.payouts.preparing.delete(sender);
        }
        return 'waiting';
    }
}
