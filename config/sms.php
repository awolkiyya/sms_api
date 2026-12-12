<?php

return [

     /*
    |--------------------------------------------------------------------------
    | SMS Gateway
    |--------------------------------------------------------------------------
    */

    'gateway' => [

        'driver' => env('SMS_DRIVER', 'dagu'),

        'simulation' => [

            'delay_ms' => (int) env(
                'SMS_SIMULATION_DELAY_MS',
                0
            ),

            'accepted' => (int) env(
                'SMS_SIMULATION_ACCEPTED',
                96
            ),

            'rejected' => (int) env(
                'SMS_SIMULATION_REJECTED',
                1
            ),

            'failed' => (int) env(
                'SMS_SIMULATION_FAILED',
                2
            ),

            'ambiguous' => (int) env(
                'SMS_SIMULATION_AMBIGUOUS',
                1
            ),

        ],

    ],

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
            Hubachiisa!

            Daldaltoota Bulchiinsa Magaalaa Adaamaa hundaaf

            Kabajamoo daldaltoota magaalaa keenyaa {owner_manager_name},

            Haaromsi heyyama daldalaa bara {year} A.L.I. hanga Muddee {payment_deadline}tti akka ta'e isin beeksifna. Guyyoota {remaining_days} qofatu hafe. Yeroo kaa'ame kana keessatti heyyama daldalaa keessan akka haaromsitan kabajaan isin yaadachiisna. Yeroo kaa'ame keessatti heyyamni daldalaa hin haaromfamne bu'uura Labsii Lakkoofsa 980/2008, Keewwata 27(4)tiin tarkaanfiin seeraa kan irratti fudhatamu ta'uu isaa ni beeksifna.

            Haaluma kanaan, daldaltoota heyyama daldalaa isaanii dursanii haaromsan hundaaf galata guddaa galchina.

            Waajjira Invastimantii fi Daldalaa Bulchiinsa Magaalaa Adaamaa.


            ማሳሰቢያ!

            ለአዳማ ከተማ አስተዳደር ነጋዴዎች በሙሉ

            ለተከበሩ የከተማችን ነጋዴ {owner_manager_name}፣

            የ{year} ዓ.ም. የንግድ ፈቃድ እድሳት እስከ ታህሣሥ {payment_deadline} ድረስ መሆኑን እያሳሰብን፣ {remaining_days} ቀናት ብቻ እንደቀሩ እናሳውቃለን። በተቀመጠው የጊዜ ገደብ ውስጥ የንግድ ፈቃዳችሁን እንድታድሱ በአክብሮት እናሳስባለን። በጊዜ ገደቡ ውስጥ ያልታደሱ የንግድ ፈቃዶች በአዋጅ ቁጥር 980/2008 አንቀጽ 27(4) መሠረት እርምጃ የሚወሰድባቸው መሆኑን እናሳውቃለን።

            በዚህ መሠረት ቀድመው የንግድ ፈቃዳቸውን ላሳደሱ ነጋዴዎች ሁሉ ምስጋናችንን እናቀርባለን።

            የአዳማ ከተማ ኢንቨስትመንትና ንግድ ጽ/ቤት።
        SMS,

        /*
        |--------------------------------------------------------------------------
        | Penalty Notice
        |--------------------------------------------------------------------------
        */

        'penalty_notice' => <<<'SMS'
            Hubachiisa!

            Kabajamoo {owner_manager_name}, heyyamni daldalaa bara {year} hanga Muddee {payment_deadline}tti hin haaromfamne. Bu'uura Labsii Lakkoofsa 980/2008, Keewwata 27(4)tiin tarkaanfiin seeraa irratti fudhatamuu akka danda'u isin beeksifna.

            Waajjira Invastimantii fi Daldalaa Bulchiinsa Magaalaa Adaamaa.


            ማሳሰቢያ!

            ክቡር/ክብርት {owner_manager_name}፣ የ{year} ዓ.ም. የንግድ ፈቃድ እስከ ታህሣሥ {payment_deadline} ድረስ አልታደሰም። በአዋጅ ቁጥር 980/2008 አንቀጽ 27(4) መሠረት ሕጋዊ እርምጃ ሊወሰድ እንደሚችል እናሳውቃለን።

            የአዳማ ከተማ ኢንቨስትመንትና ንግድ ጽ/ቤት።
        SMS,

    ],


];
