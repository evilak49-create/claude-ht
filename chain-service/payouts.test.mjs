import assert from 'node:assert/strict';
import test from 'node:test';
import { randomBytes } from 'node:crypto';
import { addressFor, Vault } from './vault.mjs';
import { ChainPayouts } from './payouts.mjs';

for (const [network, splitAt, includePrefix] of [['BEP20', 9, false], ['TRC20', 1, true], ['TRC20', 32, false]]) {
    test(`${network} key split at ${splitAt} validates ownership and persists one signed transfer`, async () => {
        const masterKey = randomBytes(32);
        const vault = new Vault(':memory:', masterKey);
        const secret = '0x' + randomBytes(32).toString('hex');
        const source = addressFor(network, secret);
        const destination = addressFor(network, '0x' + randomBytes(32).toString('hex'));
        const token = { token: 'USDT', contract: destination, decimals: 6 };
        const hash = 'a'.repeat(64);
        let prepared = 0;
        let final = false;
        const chain = {
            async prepare(wallet, key, target) {
                prepared++;
                assert.deepEqual(wallet, { address: source });
                assert.equal(key, secret);
                assert.deepEqual(target, { contract: token.contract, destination, units: 7_500_000n });
                return { hash, payload: 'test-signed-transaction' };
            },
            async head() { return 80; },
            async receipt() {
                if (!final) return null;
                return { ok: true, transfers: [{ source, address: destination, contract: token.contract, units: 7_500_000n }] };
            },
            async broadcast(signed) { assert.deepEqual(signed, { hash, payload: 'test-signed-transaction' }); },
        };
        const signer = new ChainPayouts(vault, { [network]: chain }, { networks: { [network]: { tokens: [token] } } });
        const reference = `payout-key:${network}:${source}`;
        const input = includePrefix ? secret : secret.slice(2);
        const prefix = input.slice(0, splitAt);
        assert.deepEqual(signer.enroll({ network, address: source, reference, key_prefix: prefix }), { key_reference: reference });
        assert.throws(() => signer.enroll({ network, address: source, reference, key_prefix: prefix + 'f' }), /payout_key_conflict/);
        assert.notEqual(vault.db.prepare('SELECT encrypted_prefix FROM payout_keys').get().encrypted_prefix, prefix);
        const order = { network, token: 'USDT', reference: 'withdrawal:5', source_address: source, address: destination, amount_cents: 750 };
        const suffix = input.slice(splitAt);
        const last = suffix.endsWith('0') ? '1' : '0';
        await assert.rejects(signer.authorize({ ...order, key_suffix: suffix + '0' }), /payout_key_invalid/);
        await assert.rejects(signer.authorize({ ...order, key_suffix: suffix.slice(0, -1) + last }), /payout_key_mismatch/);
        assert.equal(prepared, 0);
        const approval = { ...order, key_suffix: suffix };
        await signer.authorize(approval);
        await signer.authorize(approval);
        await assert.rejects(signer.authorize({ ...approval, amount_cents: 751 }), /payout_reference_conflict/);
        await assert.rejects(signer.authorize({ ...approval, reference: 'withdrawal:6' }), /payout_source_busy/);
        assert.equal(prepared, 1);
        const saved = vault.db.prepare('SELECT body FROM payouts').get().body;
        assert.equal(saved.includes(approval.key_suffix), false);
        await signer.tick(network);
        final = true;
        vault.db.exec('UPDATE payouts SET due_at=0');
        await signer.tick(network);
        assert.deepEqual(JSON.parse(vault.db.prepare('SELECT body FROM notifications').get().body), {
            type: 'payout', reference: order.reference, network, token: 'USDT', address: destination,
            amount_cents: 750, status: 'completed', transaction_hash: hash,
        });
        vault.db.close();
    });

    test(`${network} can replace a registered prefix and sign using its new split`, async () => {
        const vault = new Vault(':memory:', randomBytes(32));
        const secret = '0x' + randomBytes(32).toString('hex');
        const input = includePrefix ? secret : secret.slice(2);
        const source = addressFor(network, secret);
        const destination = addressFor(network, '0x' + randomBytes(32).toString('hex'));
        const method = { token: 'USDT', contract: destination, decimals: 6 };
        let prepared = 0;
        const chain = {
            async prepare(_wallet, key) {
                assert.equal(key, secret);
                prepared++;
                return { hash: 'a'.repeat(64), payload: 'test-signed-transaction' };
            },
        };
        const signer = new ChainPayouts(vault, { [network]: chain }, { networks: { [network]: { tokens: [method] } } });
        const reference = `payout-key:${network}:${source}`;
        const registration = { network, address: source, reference, key_prefix: input.slice(0, splitAt) };
        assert.throws(() => signer.enroll(registration, { replace: true }), /payout_key_not_found/);
        signer.enroll(registration);
        const updatedSplit = splitAt + 4;
        const replacement = { ...registration, key_prefix: input.slice(0, updatedSplit) };
        const previousCiphertext = vault.db.prepare('SELECT encrypted_prefix FROM payout_keys').get().encrypted_prefix;
        assert.deepEqual(signer.enroll(replacement, { replace: true }), { key_reference: reference });
        const currentCiphertext = vault.db.prepare('SELECT encrypted_prefix FROM payout_keys').get().encrypted_prefix;
        assert.notEqual(previousCiphertext, currentCiphertext);
        assert.notEqual(currentCiphertext, replacement.key_prefix);
        signer.enroll(replacement, { replace: true });
        assert.equal(vault.db.prepare('SELECT encrypted_prefix FROM payout_keys').get().encrypted_prefix, currentCiphertext);
        const order = { network, token: 'USDT', reference: 'withdrawal:9', source_address: source, address: destination, amount_cents: 750 };
        await assert.rejects(signer.authorize({ ...order, key_suffix: input.slice(splitAt) }), /payout_key_invalid/);
        await signer.authorize({ ...order, key_suffix: input.slice(updatedSplit) });
        assert.equal(prepared, 1);
        vault.db.close();
    });
}
