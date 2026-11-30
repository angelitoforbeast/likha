<?php

namespace Tests\Feature\PageSettings;

use Illuminate\Database\MySqlConnection;

/**
 * MySQL na walang server: ang grammar ng MySQL, at itinatala ang bawat SELECT at ang mga binding nito. Ang basa ng mga
 * baybay ay sinasagot ng $stored (bawat isa ay row na null ang id, gaya ng UNION); ang iba ay walang row.
 */
class FakeMySqlConnection extends MySqlConnection
{
    /** @var array<int, string> mga page_name na nagsisimula sa espasyo (ang sagot ng MySQL sa LIKE ' %') */
    public array $stored = [];

    /** @var array<int, array{sql: string, bindings: array}> */
    public array $selects = [];

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $this->selects[] = ['sql' => $query, 'bindings' => $this->prepareBindings($bindings)];
        if (! str_contains($query, 'group by `page_name`')) return [];

        return array_map(fn ($n) => (object) ['id' => null, 'provider' => null, 'key' => null, 'value' => null, 'is_secret' => null, 'page_name' => $n], $this->stored);
    }
}
