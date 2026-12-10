<?php

/*
 * Spec 368: the company of this server. Every page, user and row belongs to one company (likha or incepxion); a page or
 * user with no company row belongs to `default`. Nothing reads the request host to choose a company.
 */
return [
    // The company of a page or user without a company row. Likha's server: likha. Incepxion's server: incepxion.
    // Empty: the host of APP_URL decides (contains "incepxion" = incepxion, else likha), as ForbeastSite::self() did.
    'default' => env('APP_COMPANY'),

    // Read the company rows (page_settings site/company, app_settings company.user.<id>). Off: the server has one
    // company and no row is read at all, so no request or job makes an extra query or cache read (S-368.I). Turn on
    // (APP_COMPANY_ROWS=true) only when a second company's pages and users move onto the server.
    'rows' => (bool) env('APP_COMPANY_ROWS', false),

    'all' => ['likha', 'incepxion'],

    // Credentials per company (S-368.F): filled from env lines with the company in the name. An empty value for the
    // default company falls back to today's config key (see App\Support\CompanyConfig::MAP).
    'credentials' => [
        'likha' => [
            'services.forbeast_site.key' => env('FORBEAST_SITE_KEY_LIKHA'),
            'services.forbeast_site.secret' => env('FORBEAST_SITE_SECRET_LIKHA'),
            'services.incepxionbot.site_key' => env('INCEPXIONBOT_SITE_KEY_LIKHA'),
            'services.incepxionbot.site_secret' => env('INCEPXIONBOT_SITE_SECRET_LIKHA'),
            'services.telesms.url' => env('TELESMS_URL_LIKHA'),
            'services.telesms.order_feed_key' => env('TELESMS_ORDER_FEED_KEY_LIKHA'),
            'jnt.credentials.eccompanyid' => env('JNT_ECCOMPANYID_LIKHA'),
            'jnt.credentials.customerid' => env('JNT_CUSTOMERID_LIKHA'),
            'jnt.credentials.secret' => env('JNT_SECRET_LIKHA'),
            'jnt.credentials.api_key' => env('JNT_API_KEY_LIKHA'),
            'jnt.sender.name' => env('JNT_SENDER_NAME_LIKHA'),
            'jnt.sender.phone' => env('JNT_SENDER_PHONE_LIKHA'),
            'jnt.sender.mobile' => env('JNT_SENDER_MOBILE_LIKHA'),
            'jnt.sender.prov' => env('JNT_SENDER_PROV_LIKHA'),
            'jnt.sender.city' => env('JNT_SENDER_CITY_LIKHA'),
            'jnt.sender.area' => env('JNT_SENDER_AREA_LIKHA'),
            'jnt.sender.address' => env('JNT_SENDER_ADDRESS_LIKHA'),
            'jnt.queues.print' => env('JNT_PRINT_QUEUE_LIKHA'),
            'jnt.labels.after_booking' => env('JNT_LABEL_AFTER_BOOKING_LIKHA'),
            'services.meta_ads.app_id' => env('META_ADS_APP_ID_LIKHA'),
            'services.meta_ads.app_secret' => env('META_ADS_APP_SECRET_LIKHA'),
            'services.meta_ads.config_id' => env('META_ADS_CONFIG_ID_LIKHA'),
            'services.nexus.url' => env('NEXUS_API_URL_LIKHA'),
            'services.nexus.token' => env('NEXUS_API_TOKEN_LIKHA'),
            'app.url' => env('APP_URL_LIKHA'),
        ],
        'incepxion' => [
            'services.forbeast_site.key' => env('FORBEAST_SITE_KEY_INCEPXION'),
            'services.forbeast_site.secret' => env('FORBEAST_SITE_SECRET_INCEPXION'),
            'services.incepxionbot.site_key' => env('INCEPXIONBOT_SITE_KEY_INCEPXION'),
            'services.incepxionbot.site_secret' => env('INCEPXIONBOT_SITE_SECRET_INCEPXION'),
            'services.telesms.url' => env('TELESMS_URL_INCEPXION'),
            'services.telesms.order_feed_key' => env('TELESMS_ORDER_FEED_KEY_INCEPXION'),
            'jnt.credentials.eccompanyid' => env('JNT_ECCOMPANYID_INCEPXION'),
            'jnt.credentials.customerid' => env('JNT_CUSTOMERID_INCEPXION'),
            'jnt.credentials.secret' => env('JNT_SECRET_INCEPXION'),
            'jnt.credentials.api_key' => env('JNT_API_KEY_INCEPXION'),
            'jnt.sender.name' => env('JNT_SENDER_NAME_INCEPXION'),
            'jnt.sender.phone' => env('JNT_SENDER_PHONE_INCEPXION'),
            'jnt.sender.mobile' => env('JNT_SENDER_MOBILE_INCEPXION'),
            'jnt.sender.prov' => env('JNT_SENDER_PROV_INCEPXION'),
            'jnt.sender.city' => env('JNT_SENDER_CITY_INCEPXION'),
            'jnt.sender.area' => env('JNT_SENDER_AREA_INCEPXION'),
            'jnt.sender.address' => env('JNT_SENDER_ADDRESS_INCEPXION'),
            'jnt.queues.print' => env('JNT_PRINT_QUEUE_INCEPXION'),
            'jnt.labels.after_booking' => env('JNT_LABEL_AFTER_BOOKING_INCEPXION'),
            'services.meta_ads.app_id' => env('META_ADS_APP_ID_INCEPXION'),
            'services.meta_ads.app_secret' => env('META_ADS_APP_SECRET_INCEPXION'),
            'services.meta_ads.config_id' => env('META_ADS_CONFIG_ID_INCEPXION'),
            'services.nexus.url' => env('NEXUS_API_URL_INCEPXION'),
            'services.nexus.token' => env('NEXUS_API_TOKEN_INCEPXION'),
            'app.url' => env('APP_URL_INCEPXION'),
        ],
    ],
];
