<?php

/*
 * Spec 368 (review fix 1): today's two companies, the only place outside the tests that names them.
 *
 * Two readers: the seed migration writes them as app_settings rows (company.<slug>.<field>), and config/company.php
 * uses them as the company list while a database has no company rows yet (before that migration ran), so the J&T
 * reference prefix, the read API's site, the Forbeast transfer sites and the checklist links never depend on it.
 *
 * Not where a company is added: a new company is new app_settings rows (see config/company.php). ref_prefix is today's
 * J&T order reference prefix on both servers.
 */
return [
    'likha' => ['name' => 'Likha', 'url' => 'https://likhaaitech.com', 'ref_prefix' => 'LIKHA'],
    'incepxion' => ['name' => 'Incepxion', 'url' => 'https://incepxion.pro', 'ref_prefix' => 'LIKHA'],
];
