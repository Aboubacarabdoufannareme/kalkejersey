<?php

// Unit tests for app/services/Money.php — decimal arithmetic without
// the BCMath extension. No database access required.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../app/services/Money.php';

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name\n";
    }
}

// --- cents() parsing ---
check('cents: integer', Money::cents('123') === 12300);
check('cents: two decimals', Money::cents('123.45') === 12345);
check('cents: one decimal padded', Money::cents('5.5') === 550);
check('cents: zero', Money::cents('0') === 0);
check('cents: zero decimals', Money::cents('0.00') === 0);
check('cents: negative', Money::cents('-5.25') === -525);
check('cents: negative integer', Money::cents('-100') === -10000);
check('cents: max DECIMAL(12,2)', Money::cents('9999999999.99') === 999999999999);
check('cents: MySQL SUM trailing zeros', Money::cents('100.0000') === 10000);
check('cents: trailing zeros 6dp', Money::cents('5.500000') === 550);
check('cents: whitespace trimmed', Money::cents(' 42.10 ') === 4210);

// --- cents() rejection ---
foreach ([
    'empty' => '',
    'spaces only' => '   ',
    'exponent' => '1e3',
    'sub-cent precision' => '1.234',
    'sub-cent nonzero' => '0.001',
    'sub-cent mid' => '10.505',
    'thousands sep' => '1,000.00',
    'alpha' => 'abc',
    'plus sign' => '+5.00',
    'leading dot' => '.50',
    'trailing dot' => '5.',
    'double dot' => '1.2.3',
    'too many int digits' => '99999999999.99',
    'hex' => '0x10',
] as $label => $bad) {
    try {
        Money::cents($bad);
        check("cents rejects: $label", false);
    } catch (InvalidArgumentException $e) {
        check("cents rejects: $label", true);
    }
}

// --- compare() ---
check('compare equal', Money::compare('100.00', '100') === 0);
check('compare equal diff precision', Money::compare('5.5', '5.50') === 0);
check('compare a<b', Money::compare('9.99', '10.00') === -1);
check('compare a>b', Money::compare('10.01', '10.00') === 1);
check('compare zero', Money::compare('0', '0.00') === 0);
check('compare negative', Money::compare('-1.00', '0.00') === -1);
check('compare neg vs pos', Money::compare('-0.01', '0.00') === -1);
check('compare float-trap values', Money::compare('0.10', '0.1') === 0);
check('compare large', Money::compare('9999999999.99', '9999999999.98') === 1);

// --- sub() ---
check('sub basic', Money::sub('100.00', '30.00') === '70.00');
check('sub cents', Money::sub('10.05', '0.05') === '10.00');
check('sub borrow', Money::sub('1.00', '0.01') === '0.99');
check('sub to zero', Money::sub('5.25', '5.25') === '0.00');
check('sub negative result', Money::sub('1.00', '2.00') === '-1.00');
check('sub precision', Money::sub('9999999999.99', '0.01') === '9999999999.98');
check('sub negative operands', Money::sub('-5.00', '-2.00') === '-3.00');

// --- format() ---
check('format positive', Money::format(12345) === '123.45');
check('format zero', Money::format(0) === '0.00');
check('format small', Money::format(5) === '0.05');
check('format negative', Money::format(-525) === '-5.25');
check('format negative cents', Money::format(-1) === '-0.01');

// --- refund-scenario simulation (integer-cents math) ---
$payment = Money::cents('350.00');
$refund1 = Money::cents('100.00');
$remaining = $payment - $refund1;
check('refund scenario: 350-100=250', Money::format($remaining) === '250.00');
check('refund scenario: partial compare', Money::compare('100.00', Money::format($remaining)) < 0);
$remaining2 = $remaining - Money::cents('250.00');
check('refund scenario: full refund → 0', Money::compare(Money::format($remaining2), '0') === 0);
check('refund scenario: over-refund negative', Money::compare(Money::format($remaining2 - Money::cents('0.01')), '0') < 0);

echo "\n=== MONEY TESTS: $pass passed, $fail failed ===\n";
exit($fail === 0 ? 0 : 1);
