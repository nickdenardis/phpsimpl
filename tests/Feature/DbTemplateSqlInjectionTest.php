<?php
/**
 * Regression coverage: DbTemplate's WHERE-clause builders now escape
 * GetPrimary()/GetValue() via Prepare() instead of concatenating raw.
 */

use Simpl\DB;
use Simpl\DbTemplate;

beforeEach(function () {
    if (!defined('DBHOST')) {
        loadEnv();
    }

    $this->db = new DB();

    global $db;
    $db = $this->db;

    $this->db->Query("CREATE TABLE IF NOT EXISTS test_injection_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        status VARCHAR(50) DEFAULT 'active'
    )", '', false, false);

    $this->db->Query("DELETE FROM test_injection_users", '', false, false);

    $this->db->Perform('test_injection_users', ['email' => 'victim1@test.example.com', 'status' => 'active'], 'insert');
    $this->victimId1 = $this->db->InsertID();

    $this->db->Perform('test_injection_users', ['email' => 'victim2@test.example.com', 'status' => 'active'], 'insert');
    $this->victimId2 = $this->db->InsertID();
});

afterEach(function () {
    if (isset($this->db) && $this->db->IsConnected()) {
        $this->db->Query("DELETE FROM test_injection_users", '', false, false);
    }
});

it('does not let a crafted primary key bypass GetInfo() to another row', function () {
    $template = new DbTemplate('test_injection_users', $this->db);

    // 999 doesn't exist, so a match here would mean the quotes broke out.
    $template->SetPrimary("999' OR '1'='1");

    $found = $template->GetInfo();

    expect($found)->toBeFalse();
});

it('does not let a crafted condition value bypass Delete() into other rows', function () {
    $template = new DbTemplate('test_injection_users', $this->db);

    // Would delete every row if concatenated unescaped into the WHERE clause.
    $template->SetValue('email', "nobody@test.example.com' OR '1'='1");
    $template->Delete([], ['email']);

    $remaining = $this->db->Query('SELECT COUNT(*) as c FROM test_injection_users');
    $row = $this->db->FetchArray($remaining);

    expect((int) $row['c'])->toBe(2);
});

it('does not let a crafted condition value bypass UpdateValue() into other rows', function () {
    $template = new DbTemplate('test_injection_users', $this->db);

    // Would update every row's status if concatenated unescaped into the WHERE clause.
    $template->SetValue('email', "nobody@test.example.com' OR '1'='1");
    $template->UpdateValue('status', 'compromised', ['email']);

    $result = $this->db->Query("SELECT COUNT(*) as c FROM test_injection_users WHERE status = 'compromised'");
    $row = $this->db->FetchArray($result);

    expect((int) $row['c'])->toBe(0);
});

it('prevents SQL injection through GetList() fields, order_by, sort, offset, and limit against a real database', function () {
    $template = new DbTemplate('test_injection_users', $this->db);

    $rows = $template->GetList(
        ['email', 'id, (SELECT VERSION()) AS leaked'],
        'email; DROP TABLE test_injection_users--',
        'ASC; DROP TABLE test_injection_users--',
        '0; DROP TABLE test_injection_users--',
        '10 UNION SELECT 1,2,3'
    );

    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row)->toHaveKey('email');
        expect($row)->not->toHaveKey('leaked');
    }

    // All-invalid fields still execute cleanly using *
    $fallbackRows = $template->GetList(['1; DROP TABLE test_injection_users--']);
    expect($fallbackRows)->toHaveCount(2);

    // Array order_by and sort work cleanly
    $ordered = $template->GetList(['email'], ['status', 'email'], ['ASC', 'DESC'], 0, 1);
    expect($ordered)->toHaveCount(1);
    expect(current($ordered)['email'])->toBe('victim2@test.example.com');
});

it('prevents SQL injection through Search() against a real database', function () {
    $template = new DbTemplate('test_injection_users', $this->db);

    // Invalid search_fields returns 0 without executing SQL
    expect($template->Search('victim1', ['email) OR 1=1--'], ['email']))->toBe(0);

    // Valid search_fields with crafted RLIKE keyword safely escapes quotes
    $count = $template->Search("victim1' OR '1'='1", ['email'], ['email', 'bad_col; --']);
    expect($count)->toBe(0);

    // Legitimate search still matches
    $matched = $template->Search('victim1', ['email'], ['email']);
    expect($matched)->toBe(1);
});

it('rejects non-schema condition columns in GetInfo(), Delete(), Save(), and SetGroupBy() against a real database', function () {
    $template = new DbTemplate('test_injection_users', $this->db);
    $template->SetPrimary($this->victimId1);

    // Crafted condition column name in GetInfo()
    expect($template->GetInfo([], ['id` = 1 OR 1=1--']))->toBeFalse();

    // All-invalid fields in GetInfo() still succeeds cleanly via *
    expect($template->GetInfo(['nonexistent_col']))->toBeTrue();
    expect($template->GetValue('email'))->toBe('victim1@test.example.com');

    // Crafted condition column in Delete() does not delete any rows
    expect($template->Delete([], ['id` = 1 OR 1=1--']))->toBeFalse();
    $remaining = $this->db->Query('SELECT COUNT(*) as c FROM test_injection_users');
    expect((int) $this->db->FetchArray($remaining)['c'])->toBe(2);

    // Crafted group_by is rejected
    expect($template->SetGroupBy('status; DROP TABLE test_injection_users--'))->toBeFalse();
    expect($template->SetGroupBy('status'))->toBeTrue();
    $grouped = $template->GetList(['status']);
    expect(count($grouped))->toBe(1);
});
