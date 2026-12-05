import { readFileSync, writeFileSync } from 'node:fs';
import solc from 'solc';

const source = readFileSync(new URL('./TestToken.sol', import.meta.url), 'utf8').replace(/^\uFEFF/, '');
const input = {
    language: 'Solidity',
    sources: { 'TestToken.sol': { content: source } },
    settings: { evmVersion: 'paris', optimizer: { enabled: true, runs: 200 }, outputSelection: { '*': { '*': ['abi', 'evm.bytecode.object'] } } },
};
const result = JSON.parse(solc.compile(JSON.stringify(input)));
const errors = (result.errors || []).filter(failure => failure.severity === 'error');
if (errors.length) throw new Error(errors.map(failure => failure.formattedMessage).join('\n'));
const contract = result.contracts['TestToken.sol'].RentalTestToken;
writeFileSync(new URL('./test-token.json', import.meta.url), JSON.stringify({
    abi: contract.abi, bytecode: '0x' + contract.evm.bytecode.object,
}, null, 2) + '\n');
