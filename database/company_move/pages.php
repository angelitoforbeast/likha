<?php

/*
 * Spec 372: page names that belong to the moving company although the target's own company already uses them (owner's
 * ruling 2026-12-13, first rehearsal). company => [page names], each name as the source spells it.
 *
 * For each name, setup (company:move --phase=setup):
 *   1. writes the target's own orders under the name their macro_output_pages row with the target's company, so they stay
 *      the target's (they are not deleted or changed otherwise);
 *   2. sets the name's company row (page_settings site/company) to the moving company, also when company:tag-own already
 *      wrote the target's company there.
 * --plan lists every name with the target's orders that stay the target's, and refuses a name the target uses for
 * anything else than orders and its company row. company:tag-own never writes the target's company for these names, and
 * company:activate accepts them once every order under them has its row.
 *
 * Likha: 25 active Likha pages; Incepxion holds 2,424 older copies of their orders (Sep to Dec 3, 2025, each matching a
 * Likha order on TIMESTAMP, PAGE and fb_name, none with a waybill). Those copies stay Incepxion's orders.
 */
return [
    'likha' => [
        'Alexa Angeles',
        'Anna Martinez',
        'Annie Reyes',
        'Bianca Santos',
        'Carla Mercado',
        'Chelsea Mercado',
        'Daisy Panganiban',
        'Eunice Garcia',
        'Joy Villaluna',
        'Karla Chavez',
        'Leila Mariano',
        'Louise Antonio',
        'Luna Villafranca',
        'Maria Celeste',
        'Mia Monteverde',
        'Precious Lopez',
        'Rica Garcia',
        'Samantha Cruz',
        'Selena Dela cruz',
        'Sunshine Lopez',
        'THEA RAMOS',
        'Venice Lim',
        'Veronica Sanchez',
        'Vivien Castro',
        'Xia Alvarez',
    ],
];
