<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

/**
 * Runs the column list script of a rendered settings page in Node (spec 339, amendment 2): the page's own state
 * (its x-data), its own functions and its own save(). What save() would send is returned, not sent.
 */
trait RunsColumnSettingsScript
{
    /**
     * @param string $steps JavaScript before save(); `s` is the page's state, and what it puts in `out` is returned
     * @return array{0: mixed, 1: list<array{0: string, 1: string}>} out, and the form fields in the order they are sent
     */
    private function runSettingsScript(string $html, string $steps = ''): array
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');

        preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>(.*?)<\/script>/s', $html, $scripts);
        $script = array_values(array_filter($scripts[1], fn ($x) => str_contains($x, 'function sectionState(')));
        $this->assertCount(1, $script);
        $this->assertSame(1, preg_match_all('/x-data="(sectionState\([^"]*\))"/', $html, $state));

        $js = 'const el={classList:{add(){},remove(){}}};globalThis.document={querySelector:()=>null,getElementById:()=>el};globalThis.setTimeout=()=>0;'
            . 'globalThis.confirm=()=>true;globalThis.alert=(m)=>{throw new Error(m)};let sent=null;'
            . 'globalThis.fetch=async(u,o)=>{sent=[...o.body.entries()];return {json:async()=>({ok:true})}};'
            . $script[0] . ';(async()=>{const s=' . html_entity_decode($state[1][0], ENT_QUOTES) . ';let out=null;' . $steps
            . ';await s.save();console.log(JSON.stringify([out,sent]))})();';
        $file = tempnam(sys_get_temp_dir(), 'c339');
        file_put_contents($file, $js);
        try {
            return json_decode((new Process(['node', $file]))->mustRun()->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink($file);
        }
    }

    /** Sends those fields to the real save route as the browser does: as a form, not as JSON. */
    private function postSettingsForm(array $sent): TestResponse
    {
        parse_str(implode('&', array_map(fn ($f) => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $sent)), $fields);

        return $this->post(route('owner.column-settings.save'), $fields)->assertOk()->assertJson(['ok' => true]);
    }
}
