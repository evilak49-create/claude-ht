// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

contract RentalTestToken {
    string public constant name = "Rental Test Token";
    string public constant symbol = "rTEST";
    uint8 public constant decimals = 6;
    uint256 public constant totalSupply = 1_000_000 * 1e6;
    mapping(address => uint256) public balanceOf;
    event Transfer(address indexed from, address indexed to, uint256 value);

    constructor() {
        require(block.chainid == 97 || block.chainid == 0xcd8690dc, "Testnet only");
        balanceOf[msg.sender] = totalSupply;
        emit Transfer(address(0), msg.sender, totalSupply);
    }

    function transfer(address to, uint256 value) external returns (bool) {
        require(to != address(0), "Invalid recipient");
        balanceOf[msg.sender] -= value;
        balanceOf[to] += value;
        emit Transfer(msg.sender, to, value);
        return true;
    }
}
