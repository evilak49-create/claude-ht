import { createCipheriv, createDecipheriv, randomBytes, randomUUID } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';
import { Wallet } from 'ethers';
import { TronWeb } from 'tronweb';

export function normalizeAddress(network, value) {
    if (typeof value !== 'string') throw new Error('invalid_address');
    if (network === 'BEP20' && /^0x[0-9a-f]{40}$/i.test(value) && !/^0x0{40}$/i.test(value)) {
        return value.toLowerCase();
    }
    if (network === 'TRC20' && /^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(value) && TronWeb.isAddress(value)) {
        return value;
    }
    throw new Error('invalid_address');
}

export function addressFor(network, secret) {
    if (network === 'BEP20') return new Wallet(secret).address.toLowerCase();
    if (network === 'TRC20') return normalizeAddress(network, TronWeb.address.fromPrivateKey(secret.slice(2)));
    throw new Error('invalid_network');
}

export class Vault {
    constructor(path, masterKey) {
        if (!Buffer.isBuffer(masterKey) || masterKey.length !== 32) throw new Error('invalid_master_key');
        this.masterKey = masterKey;
        this.db = new DatabaseSync(path);
        this.db.exec(`
            PRAGMA foreign_keys = ON;
            PRAGMA journal_mode = WAL;
            PRAGMA synchronous = FULL;
            PRAGMA busy_timeout = 5000;
            CREATE TABLE IF NOT EXISTS wallets (
                key_reference TEXT PRIMARY KEY,
                network TEXT NOT NULL,
                owner TEXT NOT NULL,
                address TEXT NOT NULL,
                encrypted_key TEXT NOT NULL,
                UNIQUE(network, owner),
                UNIQUE(network, address)
            );
            CREATE TABLE IF NOT EXISTS cursors (network TEXT PRIMARY KEY, next_block INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS notifications (
                reference TEXT PRIMARY KEY,
                body TEXT NOT NULL,
                delivered INTEGER NOT NULL DEFAULT 0,
                due_at INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS jobs (
                reference TEXT PRIMARY KEY,
                network TEXT NOT NULL,
                body TEXT NOT NULL,
                state TEXT NOT NULL DEFAULT 'pending',
                next_check_at INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS signed_transactions (
                reference TEXT PRIMARY KEY,
                network TEXT NOT NULL,
                hash TEXT NOT NULL,
                payload TEXT NOT NULL
            );
        `);
        if (!this.db.prepare('PRAGMA table_info(jobs)').all().some(column => column.name === 'next_check_at')) {
            this.db.exec('ALTER TABLE jobs ADD COLUMN next_check_at INTEGER NOT NULL DEFAULT 0');
        }
        if (!this.db.prepare('PRAGMA table_info(jobs)').all().some(column => column.name === 'last_error')) {
            this.db.exec('ALTER TABLE jobs ADD COLUMN last_error TEXT');
        }
        if (!this.db.prepare('PRAGMA table_info(jobs)').all().some(column => column.name === 'signed_amount')) {
            this.db.exec('ALTER TABLE jobs ADD COLUMN signed_amount TEXT');
        }
    }

    atomic(run) {
        this.db.exec('BEGIN IMMEDIATE');
        try {
            const result = run();
            this.db.exec('COMMIT');
            return result;
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    address(network, owner) {
        return this.db.prepare('SELECT * FROM wallets WHERE network=? AND owner=?').get(network, owner);
    }

    byKey(reference) {
        return this.db.prepare('SELECT * FROM wallets WHERE key_reference=?').get(reference);
    }

    memberWallets(network) {
        return this.db.prepare("SELECT address FROM wallets WHERE network=? AND owner LIKE 'member:%'").all(network)
            .map(wallet => wallet.address);
    }

    bindMode(mode) {
        this.atomic(() => {
            this.db.exec('CREATE TABLE IF NOT EXISTS vault_mode (id INTEGER PRIMARY KEY CHECK (id = 1), mode TEXT NOT NULL)');
            const bound = this.db.prepare('SELECT mode FROM vault_mode WHERE id=1').get();
            if (bound ? bound.mode !== mode : mode === 'mainnet' && this.db.prepare('SELECT 1 FROM wallets LIMIT 1').get()) {
                throw new Error('vault_mode_mismatch');
            }
            if (!bound) this.db.prepare('INSERT INTO vault_mode(id,mode) VALUES (1,?)').run(mode);
        });
    }

    provision(network, owner, importedSecret) {
        return this.atomic(() => {
            const existing = this.address(network, owner);
            if (existing) {
                if (importedSecret && addressFor(network, importedSecret) !== existing.address) {
                    throw new Error('existing_address_mismatch');
                }
                return existing;
            }
            const secret = importedSecret || Wallet.createRandom().privateKey;
            const wallet = { key_reference: 'key_' + randomUUID(), network, owner, address: addressFor(network, secret) };
            const iv = randomBytes(12);
            const cipher = createCipheriv('aes-256-gcm', this.masterKey, iv);
            cipher.setAAD(this.associatedData(wallet));
            const encrypted = Buffer.concat([cipher.update(secret, 'utf8'), cipher.final()]);
            const blob = ['v1', iv, cipher.getAuthTag(), encrypted].map(part =>
                typeof part === 'string' ? part : part.toString('base64url')).join('.');
            this.db.prepare('INSERT INTO wallets(key_reference,network,owner,address,encrypted_key) VALUES (?,?,?,?,?)')
                .run(wallet.key_reference, network, owner, wallet.address, blob);
            return this.byKey(wallet.key_reference);
        });
    }

    decrypt(wallet) {
        const [version, iv, tag, key] = wallet.encrypted_key.split('.');
        if (version !== 'v1') throw new Error('unsupported_key_version');
        const decipher = createDecipheriv('aes-256-gcm', this.masterKey, Buffer.from(iv, 'base64url'));
        decipher.setAAD(this.associatedData(wallet));
        decipher.setAuthTag(Buffer.from(tag, 'base64url'));
        return Buffer.concat([decipher.update(Buffer.from(key, 'base64url')), decipher.final()]).toString('utf8');
    }

    associatedData(wallet) {
        return Buffer.from(JSON.stringify([wallet.key_reference, wallet.network, wallet.owner, wallet.address]));
    }

    notify(reference, body) {
        this.db.prepare('INSERT INTO notifications(reference,body) VALUES (?,?) ON CONFLICT(reference) DO NOTHING')
            .run(reference, JSON.stringify(body));
    }
}

export function publicWallet(wallet) {
    return { address: wallet.address, key_reference: wallet.key_reference };
}
