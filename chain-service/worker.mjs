import { createHmac } from 'node:crypto';
import { formatUnits, parseUnits } from 'ethers';
import { depositEvent } from './chains.mjs';

export class ChainWorker {
    constructor(vault, chains, settings, sendCallback = fetch, funding = null) {
        this.vault = vault;
        this.chains = chains;
        this.settings = settings;
        this.sendCallback = sendCallback;
        this.funding = funding;
    }

    async scan(network) {
        const chain = this.chains[network];
        const settings = this.settings.networks[network];
        const head = await chain.head();
        const safeHead = network === 'BEP20' ? head - settings.confirmations + 1 : head;
        if (safeHead < 1) return;
        const cursor = this.vault.db.prepare('SELECT next_block FROM cursors WHERE network=?').get(network);
        if (!cursor) {
            this.vault.db.prepare('INSERT INTO cursors(network,next_block) VALUES (?,?)')
                .run(network, settings.scanFrom ?? safeHead + 1);
            return;
        }
        if (cursor.next_block > safeHead) return;

        const end = Math.min(safeHead, cursor.next_block + (network === 'TRC20' ? 3 : 23));
        const members = this.vault.memberWallets(network);
        const transfers = await chain.scan(cursor.next_block, end, members);
        this.vault.atomic(() => {
            for (const transfer of transfers) {
                const token = settings.tokens.find(item => item.contract === transfer.contract);
                if (!token || transfer.units <= 0n) continue;
                const event = depositEvent(network, token, transfer, settings.confirmations);
                this.vault.notify(this.depositReference(event), event);
            }
            this.vault.db.prepare('UPDATE cursors SET next_block=? WHERE network=?').run(end + 1, network);
        });
    }

    depositReference(event) {
        return 'deposit:' + [event.network, event.transaction_hash, event.transfer_index].join(':');
    }

    async verifyDeposit(network, token, address, hash) {
        const chain = this.chains[network];
        const receipt = await chain.receipt(hash, await chain.head());
        if (!receipt?.ok) return false;
        const matching = receipt.transfers.filter(transfer => transfer.address === address
            && transfer.contract === token.contract && transfer.units > 0n);
        this.vault.atomic(() => {
            for (const transfer of matching) {
                const event = depositEvent(network, token, transfer, this.settings.networks[network].confirmations);
                const reference = this.depositReference(event);
                this.vault.notify(reference, event);
                this.vault.db.prepare('UPDATE notifications SET delivered=0,due_at=0 WHERE reference=?').run(reference);
            }
        });
        return matching.length > 0;
    }

    async deliver() {
        if (!this.settings.callback) return;
        const pending = this.vault.db.prepare('SELECT * FROM notifications WHERE delivered=0 AND due_at<=? ORDER BY rowid LIMIT 16')
            .all(Date.now());
        for (const item of pending) {
            this.vault.db.prepare('UPDATE notifications SET due_at=? WHERE reference=?').run(Date.now() + 15000, item.reference);
            const timestamp = String(Math.floor(Date.now() / 1000));
            const signature = createHmac('sha256', this.settings.webhookSecret).update(timestamp + '.' + item.body).digest('hex');
            try {
                const response = await this.sendCallback(this.settings.callback, {
                    method: 'POST', body: item.body, redirect: 'error', signal: AbortSignal.timeout(8000),
                    headers: { 'Content-Type': 'application/json', 'X-Payment-Timestamp': timestamp, 'X-Payment-Signature': signature },
                });
                if (response.status === 204) {
                    this.vault.db.prepare('UPDATE notifications SET delivered=1 WHERE reference=?').run(item.reference);
                }
            } catch {
                // The persisted notification remains due for a later retry.
            }
        }
    }

    approve(body) {
        const cloned = JSON.stringify(body);
        return this.vault.atomic(() => {
            const old = this.vault.db.prepare('SELECT body,state FROM jobs WHERE reference=?').get(body.reference);
            if (old) {
                if (old.body !== cloned) throw new Error('sweep_reference_conflict');
                return old.state === 'waiting_fee' ? 'waiting_fee' : 'queued';
            }
            const lookup = this.vault.db.prepare('SELECT body,delivered FROM notifications WHERE reference=?');
            const existing = this.vault.db.prepare(`SELECT 1 FROM jobs WHERE network=? AND state<>'failed'
                AND json_extract(body, '$.source_address')=? AND (
                    (json_extract(body, '$.source_transaction_hash')=? AND json_extract(body, '$.source_transfer_index')=?)
                    OR EXISTS (SELECT 1 FROM json_each(body, '$.credits')
                        WHERE json_extract(value, '$.source_transaction_hash')=? AND json_extract(value, '$.source_transfer_index')=?)
                ) LIMIT 1`);
            for (const credit of body.credits ?? [body]) {
                const receipt = lookup.get(this.depositReference({ network:body.network,
                    transaction_hash:credit.source_transaction_hash, transfer_index:credit.source_transfer_index }));
                const event = receipt && JSON.parse(receipt.body);
                if (!receipt?.delivered || event.address !== body.source_address || event.token !== body.token
                    || event.contract !== body.contract || event.amount !== credit.amount) {
                    throw new Error('sweep_does_not_match_credited_transfer');
                }
                const { source_transaction_hash: hash, source_transfer_index: index } = credit;
                if (existing.get(body.network, body.source_address, hash, index, hash, index)) throw new Error('transfer_already_reserved');
            }

            this.vault.db.prepare('INSERT INTO jobs(reference,network,body) VALUES (?,?,?)')
                .run(body.reference, body.network, cloned);
            return 'queued';
        });
    }

    async sweep(network) {
        const job = this.vault.db.prepare(`
            SELECT * FROM jobs WHERE network=? AND state IN ('pending','waiting_fee','verify')
                AND next_check_at<=? ORDER BY CASE state WHEN 'pending' THEN 0 WHEN 'waiting_fee' THEN 1 ELSE 2 END,rowid LIMIT 1
        `).get(network, Date.now());
        if (!job) return;
        try {
            await this.processSweep(network, job);
            this.vault.db.prepare("UPDATE jobs SET last_error=NULL WHERE reference=? AND state<>'failed'").run(job.reference);
        } catch (error) {
            this.vault.db.prepare('UPDATE jobs SET last_error=?,next_check_at=? WHERE reference=?')
                .run('chain_unavailable', Date.now() + 15000, job.reference);
            throw error;
        }
    }

    async processSweep(network, job) {
        const chain = this.chains[network];
        const settings = this.settings.networks[network];
        const jobData = JSON.parse(job.body);
        const source = this.vault.byKey(jobData.key_reference);
        const head = await chain.head();
        const existing = this.saved(job.reference + ':token');
        if (existing) {
            const result = job.state === 'verify' ? await chain.receipt(existing.hash, head) : await this.chainResult(chain, existing, head);
            if (!result) {
                const expiry = existing.payload.raw_data?.expiration;
                if (job.state === 'verify' || expiry && expiry <= Date.now() - 5 * 60 * 1000) {
                    this.deferVerification(job.reference);
                } else if (jobData.funding_batch) {
                    this.vault.db.prepare('UPDATE jobs SET next_check_at=? WHERE reference=?').run(Date.now() + 5000, job.reference);
                }
                return;
            }
            const units = this.tokenUnits(settings, jobData, job.signed_amount ?? jobData.amount);
            const match = result.transfers.some(transfer => transfer.contract === jobData.contract
                && transfer.source === jobData.source_address && transfer.address === jobData.address
                && transfer.units === units);
            if (result.ok && !match) {
                this.deferVerification(job.reference);
                return;
            }
            this.finish(job, jobData, result.ok ? 'completed' : 'failed', existing.hash, result.ok ? job.signed_amount : null);
            return;
        }

        if (job.state === 'verify' && jobData.funding_batch) {
            const result = await this.funding.fund(chain, job, jobData, null, head);
            if (result === 'failed') this.finish(job, jobData, 'failed', null);
            else if (result === 'funded') this.vault.db.prepare("UPDATE jobs SET state='pending',next_check_at=0 WHERE reference=?").run(job.reference);
            else this.deferVerification(job.reference);
            return;
        }

        if (jobData.funding_batch && this.funding.feePending(job.reference)) {
            const result = await this.funding.fund(chain, job, jobData, null, head);
            if (result === 'failed') this.finish(job, jobData, 'failed', null);
            else if (result === 'verify') this.deferVerification(job.reference);
            else this.vault.db.prepare('UPDATE jobs SET next_check_at=? WHERE reference=?').run(Date.now() + 5000, job.reference);
            return;
        }

        if (this.funding?.addressBusy(network, jobData.source_address, job.reference)) {
            this.vault.db.prepare('UPDATE jobs SET next_check_at=? WHERE reference=?').run(Date.now() + 5000, job.reference);
            return;
        }

        const units = jobData.credits ? await chain.tokenBalance(jobData.contract, source.address) : this.tokenUnits(settings, jobData);
        if (jobData.credits && units === 0n) {
            this.finish(job, jobData, 'empty', null, '0');
            return;
        }
        const target = { destination: jobData.address, contract: jobData.contract, units,
            fundFees: Boolean(jobData.funding_batch) };
        const signed = await chain.prepare(source, this.vault.decrypt(source), target);
        if (signed.waitForBalance) {
            this.vault.db.prepare("UPDATE jobs SET state='waiting_fee',next_check_at=? WHERE reference=?")
                .run(Date.now() + 10000, job.reference);
            return;
        }
        if (signed.shortfall > 0n) {
            if (jobData.funding_batch) {
                const result = await this.funding.fund(chain, job, jobData, signed.shortfall, head);
                if (result === 'failed') {
                    this.finish(job, jobData, 'failed', null);
                    return;
                }
                if (result === 'verify') {
                    this.deferVerification(job.reference);
                    return;
                }
            }
            this.vault.db.prepare("UPDATE jobs SET state='waiting_fee',next_check_at=? WHERE reference=?")
                .run(Date.now() + 15000, job.reference);
            return;
        }
        if (jobData.credits && await chain.tokenBalance(jobData.contract, source.address) !== target.units) {
            // No token transaction has been saved or sent. Read the new balance on the next turn.
            this.vault.db.prepare('UPDATE jobs SET next_check_at=? WHERE reference=?').run(Date.now() + 5000, job.reference);
            return;
        }
        const signedAmount = jobData.credits ? formatUnits(target.units, this.tokenDecimals(settings, jobData)) : null;
        this.vault.atomic(() => {
            this.funding?.discardUnsentFee(job.reference);
            this.persist(job.reference + ':token', network, signed);
            this.vault.db.prepare("UPDATE jobs SET state='pending',next_check_at=0,signed_amount=? WHERE reference=?").run(signedAmount, job.reference);
        });
        await this.chainResult(chain, signed, head);
    }

    tokenDecimals(settings, data) {
        return settings.tokens.find(item => item.contract === data.contract && item.token === data.token).decimals;
    }

    tokenUnits(settings, data, amount = data.amount) {
        return parseUnits(amount, this.tokenDecimals(settings, data));
    }

    deferVerification(reference) {
        this.vault.db.prepare("UPDATE jobs SET state='verify',next_check_at=? WHERE reference=?").run(Date.now() + 60000, reference);
    }

    saved(key) {
        const row = this.vault.db.prepare('SELECT hash,payload FROM signed_transactions WHERE reference=?').get(key);
        return row && { hash: row.hash, payload: JSON.parse(row.payload) };
    }

    persist(reference, network, transaction) {
        this.vault.db.prepare('INSERT INTO signed_transactions(reference,network,hash,payload) VALUES (?,?,?,?)')
            .run(reference, network, transaction.hash, JSON.stringify(transaction.payload));
    }

    async chainResult(chain, signed, head) {
        const receipt = await chain.receipt(signed.hash, head);
        if (receipt) return receipt;
        try {
            if (signed.payload.raw_data?.expiration && signed.payload.raw_data.expiration <= Date.now()) return null;
            await chain.broadcast(signed);
        } catch {
            // Reuse the persisted transaction and hash even if broadcast is uncertain.
        }
        return null;
    }

    finish(job, data, status, hash, actualAmount = null) {
        this.vault.atomic(() => {
            if (status === 'empty') this.funding.discardUnsentFee(job.reference);
            this.vault.db.prepare('UPDATE jobs SET state=?,last_error=NULL WHERE reference=?').run(status, job.reference);
            this.vault.notify(job.reference, {
                type: 'sweep', reference: job.reference, status, network: data.network,
                address: data.address, transaction_hash: hash,
                ...(actualAmount !== null && { actual_amount: actualAmount }),
            });
        });
    }
}
