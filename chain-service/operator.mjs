import { readFileSync } from 'node:fs';
import { parseUnits } from 'ethers';
import { Vault, normalizeAddress } from './vault.mjs';
import { buildBepChain, buildTronChain } from './chains.mjs';
import { readSettings, secretFile } from './server.mjs';

function loadVault() {
    return new Vault(process.env.CHAIN_DATABASE, Buffer.from(secretFile(process.env.CHAIN_MASTER_FILE), 'base64'));
}

function operatorChains(settings) {
    return { BEP20: buildBepChain(settings.networks.BEP20), TRC20: buildTronChain(settings.networks.TRC20) };
}

async function run() {
    const settings = readSettings();
    if (settings.mode !== 'testnet') throw new Error('invalid_operator_command');
    const vault = loadVault();
    const command = process.argv[2];
    const networks = ['TRC20','BEP20'];

    if (command === 'init' || command === 'balances') {
        const chains = command === 'balances' ? operatorChains(settings) : null;
        const output = {};
        for (const network of networks) {
            const gas = vault.provision(network,'platform:gas');
            const treasury = vault.provision(network,'platform:treasury');
            output[network] = { gas_address: gas.address, treasury_address: treasury.address };
            if (chains) {
                try {
                    await chains[network].head();
                    output[network].gas_balance_atomic = String(await chains[network].balance(gas.address));
                } catch {
                    output[network].error = 'RPC unavailable';
                }
            }
        }
        console.log(JSON.stringify(output));
        return;
    }

    const [network, tokenCode, member, value, testId] = process.argv.slice(3);
    if (command !== 'send-test-deposit' || !networks.includes(network)
        || !/^[1-9]\d{0,17}$/.test(member || '') || !/^\d{1,5}(?:\.\d{1,6})?$/.test(value || '')
        || !/^[a-zA-Z0-9_-]{1,40}$/.test(testId || '')) throw new Error('invalid_operator_command');
    const chain = operatorChains(settings)[network];
    const token = settings.networks[network].tokens.find(token => token.token === tokenCode);
    const sender = vault.address(network, 'platform:gas');
    const receiver = vault.address(network, 'member:' + member);
    if (!token || !sender || !receiver) throw new Error('missing_test_wallet_or_token');
    const reference = ['test-deposit', network, tokenCode, member, value, testId].join(':');
    const row = vault.db.prepare('SELECT hash,payload FROM signed_transactions WHERE reference=?').get(reference);
    const head = await chain.head();
    if (row) {
        if (!await chain.receipt(row.hash, head)) {
            await chain.broadcast({ hash: row.hash, payload: JSON.parse(row.payload) });
        }
        console.log(JSON.stringify({ network, transaction_hash: row.hash, from: sender.address, to: receiver.address }));
        return;
    }

    const units = parseUnits(value, token.decimals);
    if (units <= 0n) throw new Error('test_value_must_be_positive');
    const signed = await chain.prepare(sender, vault.decrypt(sender), {
        contract: token.contract, destination: normalizeAddress(network, receiver.address), units,
    });
    if (!signed.hash) throw new Error('fund_platform_test_wallet');
    vault.db.prepare('INSERT INTO signed_transactions(reference,network,hash,payload) VALUES (?,?,?,?)')
        .run(reference, network, signed.hash, JSON.stringify(signed.payload));
    await chain.broadcast(signed);
    console.log(JSON.stringify({ network, transaction_hash: signed.hash, from: sender.address, to: receiver.address }));
}

run().catch(error => {
    const safe = ['invalid_operator_command','missing_test_wallet_or_token','fund_platform_test_wallet','test_value_must_be_positive'];
    console.error(safe.includes(error.message) ? error.message : 'testnet operation failed');
    process.exitCode = 1;
});
