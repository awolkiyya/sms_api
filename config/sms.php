<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SMS Campaign Settings
    |--------------------------------------------------------------------------
    */

    'campaigns' => [

        /*
         * Maximum total SMS sending attempts per recipient,
         * including the initial attempt.
         */
        'max_attempts' => 3,

    ],

    /*
    |--------------------------------------------------------------------------
    | SMS Messages
    |--------------------------------------------------------------------------
    */

    'messages' => [

        /*
        |--------------------------------------------------------------------------
        | Payment Reminder
        |--------------------------------------------------------------------------
        */

        'payment_reminder' => <<<'SMS'
Kabajamoo {owner_manager_name}, yeroon haaromsa hayyama daldalaa bara {year} hanga {payment_deadline}tti kan xumuramu ta'uun isaa ni beekama. Kanaafuu, guyyaa xumuraa kaffaltii ga'uuf guyyaa {remaining_days} qofa waan hafeef, maaloo kaffaltii keessan yeroo isaa eeggatanii raawwadhaa.

Waajjira Daldalaa Bulchiinsa Magaalaa Adaamaa irraa.

ክቡር/ክብርት {owner_manager_name}፣ የ{year} ዓ.ም. የንግድ ፈቃድ እድሳት ጊዜ እስከ {payment_deadline} ድረስ መሆኑን እናሳውቃለን። የክፍያ የመጨረሻ ቀን ለመድረስ {remaining_days} ቀናት ብቻ ስለቀሩ፣ እባክዎ ክፍያዎን በጊዜው ይፈጽሙ።

ከአዳማ ከተማ አስተዳደር ንግድ ጽሕፈት ቤት።
SMS,

        /*
        |--------------------------------------------------------------------------
        | Penalty Notice
        |--------------------------------------------------------------------------
        */

        'penalty_notice' => <<<'SMS'
Kabajamoo {owner_manager_name}, abbaa/bulchaa daldalaa {business_name}, kaffaltiin haaromsa hayyama daldalaa bara {year} hanga {payment_deadline}tti hin raawwatamne. Kanaafuu, adabbiin hayyama daldalaa har'a irraa eegalee hojii irra ooleera.

Waajjira Daldalaa Bulchiinsa Magaalaa Adaamaa irraa.

ክቡር/ክብርት {owner_manager_name}፣ የ{business_name} ባለቤት/ሥራ አስኪያጅ፣ የ{year} የንግድ ፈቃድ እድሳት ክፍያ እስከ {payment_deadline} ድረስ አልተፈጸመም። ስለዚህ የንግድ ፈቃድ እድሳት ቅጣት ከዛሬ ጀምሮ ተግባራዊ ሆኗል።

ከአዳማ ከተማ አስተዳደር ንግድ ጽሕፈት ቤት።
SMS,

    ],

];
