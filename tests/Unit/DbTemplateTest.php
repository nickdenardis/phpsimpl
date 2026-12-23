<?php

use Simpl\DbTemplate;

beforeEach(function () {
    $this->reflection = new ReflectionClass(DbTemplate::class);
    $this->template = $this->reflection->newInstanceWithoutConstructor();
    $this->validTypeMethod = $this->reflection->getMethod('ValidType');
    $this->validTypeMethod->setAccessible(true);
});

it('identifies unsigned fields using PHP 8.2 mysqli flags', function () {
    $field = (object) [
        'name'  => 'id',
        'type'  => MYSQLI_TYPE_LONG,
        'flags' => MYSQLI_UNSIGNED_FLAG | MYSQLI_NUM_FLAG,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('unsigned');
});

it('identifies unsigned fields using legacy property', function () {
    $field = (object) [
        'name'     => 'id',
        'type'     => 3,
        'unsigned' => 1,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('unsigned');
});

it('identifies float/double/decimal fields using PHP 8.2 type constants', function ($typeConstant) {
    $field = (object) [
        'name'  => 'amount',
        'type'  => $typeConstant,
        'flags' => MYSQLI_NUM_FLAG,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('float');
})->with([
    'MYSQLI_TYPE_FLOAT'      => [MYSQLI_TYPE_FLOAT],
    'MYSQLI_TYPE_DOUBLE'     => [MYSQLI_TYPE_DOUBLE],
    'MYSQLI_TYPE_DECIMAL'    => [MYSQLI_TYPE_DECIMAL],
    'MYSQLI_TYPE_NEWDECIMAL' => [MYSQLI_TYPE_NEWDECIMAL],
]);

it('identifies real/float fields using legacy string type', function () {
    $field = (object) [
        'name' => 'amount',
        'type' => 'real',
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('float');
});

it('identifies integer fields using PHP 8.2 numeric flag', function () {
    $field = (object) [
        'name'  => 'count',
        'type'  => MYSQLI_TYPE_LONG,
        'flags' => MYSQLI_NUM_FLAG,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('int');
});

it('identifies integer fields using legacy numeric property', function () {
    $field = (object) [
        'name'    => 'count',
        'numeric' => 1,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('int');
});

it('identifies email field by column name', function () {
    $field = (object) [
        'name'  => 'email',
        'type'  => MYSQLI_TYPE_VAR_STRING,
        'flags' => 0,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('email');
});

it('returns NULL for standard non-numeric string fields', function () {
    $field = (object) [
        'name'  => 'username',
        'type'  => MYSQLI_TYPE_VAR_STRING,
        'flags' => 0,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBeNull();
});

it('prioritizes unsigned over int validation rule', function () {
    // Unsigned fields set both MYSQLI_UNSIGNED_FLAG and MYSQLI_NUM_FLAG
    $field = (object) [
        'name'  => 'id',
        'type'  => MYSQLI_TYPE_LONG,
        'flags' => MYSQLI_UNSIGNED_FLAG | MYSQLI_NUM_FLAG,
    ];

    $result = $this->validTypeMethod->invokeArgs($this->template, [&$field]);
    expect($result)->toBe('unsigned');
});

it('exports a row with a null column value without a deprecation notice', function () {
    $resultsProperty = $this->reflection->getProperty('results');
    $resultsProperty->setAccessible(true);
    $resultsProperty->setValue($this->template, [
        ['username' => 'jdoe', 'bio' => null],
    ]);

    $errors = [];
    set_error_handler(function ($no, $str) use (&$errors) {
        $errors[] = $str;
        return true;
    });

    $xml = $this->template->Export('xml', ['username', 'bio']);

    restore_error_handler();

    expect($errors)->toBe([]);
    expect($xml)->toContain('<username>jdoe</username>');
});

it('handles non-object inputs gracefully in ValidType()', function ($input) {
    $result = $this->validTypeMethod->invokeArgs($this->template, [&$input]);
    expect($result)->toBeNull();
})->with([
    'null'     => [null],
    'boolean'  => [false],
    'string'   => ['not_an_object'],
    'array'    => [['name' => 'email']],
]);

it('executes Search() with joined tables and non-returned search fields without warnings', function () {
    $fakeDb = new class {
        public array $queries = [];
        private array $rows = [
            ['id' => 1, 'title' => 'Campus Map', 'description' => null],
        ];
        private int $idx = 0;

        public function Prepare($value)
        {
            return addslashes((string) $value);
        }

        public function Query($query, $database = '')
        {
            $this->queries[] = $query;
            $this->idx = 0;
            return true;
        }

        public function FetchArray($result)
        {
            if ($this->idx < count($this->rows)) {
                return $this->rows[$this->idx++];
            }
            return false;
        }
    };

    $makeFields = function (array $names) {
        $fields = [];
        foreach ($names as $name) {
            $f = new \Simpl\Field(new \Simpl\Validate());
            $f->Set('name', $name);
            $fields[$name] = $f;
        }
        return $fields;
    };

    $fieldsProp = $this->reflection->getProperty('fields');
    $fieldsProp->setAccessible(true);

    $main = $this->reflection->newInstanceWithoutConstructor();
    $main->table = 'locations';
    $main->database = 'maps_db';
    $main->primary = 'id';
    $fieldsProp->setValue($main, $makeFields(['id', 'title', 'description', 'notes', 'cat_id']));

    $joined = $this->reflection->newInstanceWithoutConstructor();
    $joined->table = 'categories';
    $joined->database = 'maps_db';
    $joined->primary = 'cat_id';
    $fieldsProp->setValue($joined, $makeFields(['cat_id', 'cat_name']));

    $dbLinkProp = $this->reflection->getProperty('db_link');
    $dbLinkProp->setAccessible(true);
    $dbLinkProp->setValue($main, $fakeDb);

    $main->Join($joined, 'cat_id', 'LEFT');

    $errors = [];
    set_error_handler(function ($no, $str) use (&$errors) {
        $errors[] = $str;
        return true;
    });

    // 'notes' is in $search_fields but not in $return_fields; 'description' is NULL in row
    $count = $main->Search('Campus', ['title', 'description', 'notes'], ['title']);

    restore_error_handler();

    expect($errors)->toBe([]);
    expect($count)->toBe(1);
    expect($fakeDb->queries[0])->toContain('LEFT JOIN `maps_db`.`categories`');
});

it('renders DisplayList() with unmapped int_options and options without undefined array key warnings', function () {
    if (!defined('SIMPL_TABLE_STRIPES')) {
        define('SIMPL_TABLE_STRIPES', true);
    }
    $_SERVER['PHP_SELF'] = '/index.php';
    $_SESSION = [];

    $fieldObj = new \Simpl\Field(new \Simpl\Validate());
    $fieldObj->Set('name', 'status');
    $fieldObj->Set('label', 'Status');
    $fieldObj->Set('options', ['1' => 'Published']);

    $fieldsProp = $this->reflection->getProperty('fields');
    $fieldsProp->setAccessible(true);
    $fieldsProp->setValue($this->template, ['status' => $fieldObj]);

    $this->template->table = 'locations';
    $this->template->primary = 'id';
    $this->template->results = [
        1 => ['id' => 1, 'status' => 'unmapped_value'],
    ];

    $errors = [];
    set_error_handler(function ($no, $str) use (&$errors) {
        $errors[] = $str;
        return true;
    });

    ob_start();
    $this->template->DisplayList(
        ['status', 'virtual_column'],
        ['status' => '<a href="?id={$item_id}">{$data}</a>'],
        ['virtual_column' => ['only_mapped' => 'Yes']],
        false
    );
    $output = ob_get_clean();

    restore_error_handler();

    expect($errors)->toBe([]);
    expect($output)->toContain('table_locations');
});

function makeMockDbTemplate(string $database, string $table, string $primary, array $fieldNames, $fakeDb = null): DbTemplate
{
    $ref = new ReflectionClass(DbTemplate::class);
    $tpl = $ref->newInstanceWithoutConstructor();
    $tpl->database = $database;
    $tpl->table = $table;
    $tpl->primary = $primary;

    $fields = [];
    foreach ($fieldNames as $name) {
        $f = new \Simpl\Field(new \Simpl\Validate());
        $f->Set('name', $name);
        $f->Set('display', 1);
        $fields[$name] = $f;
    }

    $fieldsProp = $ref->getProperty('fields');
    $fieldsProp->setAccessible(true);
    $fieldsProp->setValue($tpl, $fields);

    if ($fakeDb !== null) {
        $dbLinkProp = $ref->getProperty('db_link');
        $dbLinkProp->setAccessible(true);
        $dbLinkProp->setValue($tpl, $fakeDb);
    }

    return $tpl;
}

function makeQueryCapturingDb(array $rows = [])
{
    return new class($rows) {
        public array $queries = [];
        public array $performs = [];
        public array $prepared = [];
        private array $rows;
        private int $idx = 0;

        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function Prepare($value)
        {
            $escaped = addslashes((string) $value);
            $this->prepared[] = $value;
            return $escaped;
        }

        public function Query($query, $database = '')
        {
            $this->queries[] = $query;
            $this->idx = 0;
            return true;
        }

        public function Perform($table, $data, $action = 'insert', $parameters = '', $db = '')
        {
            $this->performs[] = [
                'table' => $table,
                'data' => $data,
                'action' => $action,
                'parameters' => $parameters,
                'db' => $db,
            ];
            return true;
        }

        public function IsConnected()
        {
            return true;
        }

        public function NumRows($result)
        {
            return count($this->rows);
        }

        public function RowsAffected()
        {
            return 1;
        }

        public function ClearCache($type = '')
        {
            return true;
        }

        public function FetchArray($result)
        {
            if ($this->idx < count($this->rows)) {
                return $this->rows[$this->idx++];
            }
            return false;
        }
    };
}

it('preserves GetList() special cases for default, wildcard, count, flat fields, and joined multi-array fields', function () {
    $fakeDb = makeQueryCapturingDb([['id' => 1, 'title' => 'Alpha', 'count' => 5]]);
    $main = makeMockDbTemplate('app_db', 'pages', 'id', ['id', 'parent_id', 'title', 'display_name'], $fakeDb);
    $joined = makeMockDbTemplate('app_db', 'sites', 'site_id', ['site_id', 'site_name'], $fakeDb);

    $main->GetList();
    expect($fakeDb->queries[0])->toBe('SELECT `app_db`.`pages`.* FROM `app_db`.`pages`');

    $main->GetList('*');
    expect($fakeDb->queries[1])->toBe('SELECT `app_db`.`pages`.* FROM `app_db`.`pages`');

    $main->GetList('');
    expect($fakeDb->queries[2])->toBe('SELECT `app_db`.`pages`.* FROM `app_db`.`pages`');

    $main->GetList(null);
    expect($fakeDb->queries[3])->toBe('SELECT `app_db`.`pages`.* FROM `app_db`.`pages`');

    $countRes = $main->GetList('count');
    expect($fakeDb->queries[4])->toBe('SELECT count(*) as `count` FROM `app_db`.`pages`');
    expect($countRes['count'])->toBe(5);

    $main->GetList(['title']);
    expect($fakeDb->queries[5])->toBe('SELECT `app_db`.`pages`.`id`, `app_db`.`pages`.`title` FROM `app_db`.`pages`');

    $main->Join($joined, 'site_id=id', 'LEFT');
    $main->GetList([['title'], ['site_name']]);
    expect($fakeDb->queries[6])->toBe(
        'SELECT `app_db`.`pages`.`id`, `app_db`.`pages`.`title`, `app_db`.`sites`.`site_id`, `app_db`.`sites`.`site_name` FROM `app_db`.`pages` LEFT JOIN `app_db`.`sites` ON (`app_db`.`sites`.site_id = `app_db`.`pages`.id)'
    );
});

it('strips SQL injection payloads from GetList() fields, order_by, sort, offset, and limit', function () {
    $fakeDb = makeQueryCapturingDb();
    $main = makeMockDbTemplate('app_db', 'pages', 'id', ['id', 'parent_id', 'display_name'], $fakeDb);

    // Mixed valid + injected fields, injected order_by/sort, injected offset/limit
    $main->GetList(
        ['display_name', 'id, (SELECT password FROM users LIMIT 1) AS x', 123, null],
        'display_name; DROP TABLE pages--',
        'ASC; DROP TABLE pages--',
        '0 UNION SELECT 1',
        '10; DROP TABLE pages--'
    );

    expect($fakeDb->queries[0])->toBe(
        'SELECT `app_db`.`pages`.`id`, `app_db`.`pages`.`display_name` FROM `app_db`.`pages` LIMIT 0, 10'
    );

    // All invalid fields fall back cleanly to table.*
    $main->GetList(['1; DROP TABLE pages--', 'not_a_column']);
    expect($fakeDb->queries[1])->toBe('SELECT `app_db`.`pages`.* FROM `app_db`.`pages`');

    // Array order_by and sort with valid and invalid entries
    $main->GetList(
        [],
        ['parent_id', 'evil; --', 'display_name'],
        ['asc', 'DESC; --', 'DESC; DROP TABLE pages']
    );
    expect($fakeDb->queries[2])->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` ORDER BY `app_db`.`pages`.`parent_id` ASC, `app_db`.`pages`.`display_name`'
    );

    // Valid scalar order_by with valid/invalid sort
    $main->GetList([], 'display_name', 'desc');
    expect($fakeDb->queries[3])->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` ORDER BY `app_db`.`pages`.`display_name` DESC'
    );

    $main->GetList([], 'display_name', 'DESC, (SELECT 1)');
    expect($fakeDb->queries[4])->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` ORDER BY `app_db`.`pages`.`display_name`'
    );

    // Offset > 0 with limit 0 uses valid MySQL max limit instead of LIMIT 10, 0
    $main->GetList([], '', '', 10, 0);
    expect($fakeDb->queries[5])->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` LIMIT 10, 18446744073709551615'
    );

    // Negative offset/limit are clamped to 0 and omitted
    $main->GetList([], '', '', -5, -10);
    expect($fakeDb->queries[6])->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages`'
    );
});

it('hardens Search() against invalid search_fields, invalid return_fields, and escapes RLIKE terms via Prepare()', function () {
    $fakeDb = makeQueryCapturingDb();
    $main = makeMockDbTemplate('app_db', 'pages', 'id', ['id', 'title', 'body'], $fakeDb);

    // All invalid search fields: returns 0 without executing a query
    $count = $main->Search('hello', ['1=1 OR title', 'nonexistent'], ['title']);
    expect($count)->toBe(0);
    expect($fakeDb->queries)->toBe([]);

    // Mixed valid/invalid search_fields and all-invalid return_fields + quote in keyword
    $main->Search("O'Reilly", ['title', 'bad_col; DROP TABLE pages--'], ['invalid_col']);
    expect($fakeDb->queries)->toHaveCount(1);
    expect($fakeDb->queries[0])->toBe(
        "SELECT `app_db`.`pages`.* FROM `app_db`.`pages` WHERE (`app_db`.`pages`.`title` RLIKE '[[:<:]]O\\'Reilly[[:>:]]')"
    );
    expect($fakeDb->prepared)->toContain("[[:<:]]O'Reilly[[:>:]]");
});

it('validates column names in GetInfo(), Save(), UpdateValue(), Delete(), and SetGroupBy()', function () {
    $fakeDb = makeQueryCapturingDb([['id' => 1, 'title' => 'Alpha']]);
    $main = makeMockDbTemplate('app_db', 'pages', 'id', ['id', 'title', 'status'], $fakeDb);
    $main->SetPrimary(1);
    $main->SetValue('title', 'Alpha');
    $main->SetValue('status', 'active');

    // GetInfo() with all-invalid fields falls back to * instead of producing SELECT  FROM
    expect($main->GetInfo(['not_a_col', 'id; --']))->toBeTrue();
    expect($fakeDb->queries[0])->toBe("SELECT * FROM `pages` WHERE `id` = '1' LIMIT 1");

    // GetInfo() with invalid condition column returns false without executing a query
    $before = count($fakeDb->queries);
    expect($main->GetInfo([], ['id` OR 1=1--']))->toBeFalse();
    expect(count($fakeDb->queries))->toBe($before);

    // Delete() with invalid condition column returns false without executing a query
    expect($main->Delete([], ['id` OR 1=1--']))->toBeFalse();
    expect(count($fakeDb->queries))->toBe($before);

    // UpdateValue() with invalid condition column returns false without calling Perform()
    expect($main->UpdateValue('status', 'archived', ['id` OR 1=1--']))->toBeFalse();
    expect($fakeDb->performs)->toBe([]);

    // Save() with invalid force_on column returns false without calling Perform()
    expect($main->Save([], 'update', ['id` OR 1=1--']))->toBeFalse();
    expect($fakeDb->performs)->toBe([]);

    // SetGroupBy() rejects injected column names and accepts valid single/comma-separated/array columns
    $groupTemplate = makeMockDbTemplate('app_db', 'pages', 'id', ['id', 'title', 'status'], $fakeDb);
    expect($groupTemplate->SetGroupBy('status; DROP TABLE pages--'))->toBeFalse();
    expect($groupTemplate->SetGroupBy('status, title'))->toBeTrue();
    $groupTemplate->GetList();
    expect(end($fakeDb->queries))->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` GROUP BY `app_db`.`pages`.`status`, `app_db`.`pages`.`title`'
    );

    expect($groupTemplate->SetGroupBy(['status', 'evil; --']))->toBeTrue();
    $groupTemplate->GetList();
    expect(end($fakeDb->queries))->toBe(
        'SELECT `app_db`.`pages`.* FROM `app_db`.`pages` GROUP BY `app_db`.`pages`.`status`'
    );
});

