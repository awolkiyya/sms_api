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
    
            Obbo/Aadde {owner_manager_name},
    
            Haaromsi heyyama daldalaa bara {year} A.L.I. hanga Muddee {payment_deadline}tti akka ta'e isin beeksifna. Guyyoota {remaining_days} qofatu hafe. Lakkoofsi heyyama daldalaa hin haaromfamne {unrenewed_license_count} dha.
    
            Yeroo kaa'ame keessatti heyyamni daldalaa hin haaromfamne bu'uura Labsii Lakkoofsa 980/2008, Keewwata 27(4)tiin tarkaanfiin seeraa kan irratti fudhatamu ta'uu isaa ni beeksifna.
    
            Waajjira Invastimantii fi Daldalaa Bulchiinsa Magaalaa Adaamaa.
    
            ማሳሰቢያ!
    
            ለአዳማ ከተማ አስተዳደር ነጋዴዎች በሙሉ
    
            አቶ/ወ/ሮ {owner_manager_name}፣
    
            የ{year} ዓ.ም. የንግድ ፈቃድ እድሳት እስከ ታህሣሥ {payment_deadline} ድረስ መሆኑን እያሳሰብን፣ {remaining_days} ቀናት ብቻ እንደቀሩ እናሳውቃለን። ያልታደሱ የንግድ ፈቃዶች ብዛት {unrenewed_license_count} ነው።
    
            በጊዜ ገደቡ ውስጥ ያልታደሱ የንግድ ፈቃዶች በአዋጅ ቁጥር 980/2008 አንቀጽ 27(4) መሠረት እርምጃ የሚወሰድባቸው መሆኑን እናሳውቃለን።
    
            የአዳማ ከተማ ኢንቨስትመንትና ንግድ ጽ/ቤት።
            SMS,
    
        /*
        |--------------------------------------------------------------------------
        | Penalty Notice
        |--------------------------------------------------------------------------
        */
    
        'penalty_notice' => <<<'SMS'
            Hubachiisa!
    
            Daldaltoota Bulchiinsa Magaalaa Adaamaa hundaaf
    
            Obbo/Aadde {owner_manager_name},
    
            Haaromsi heyyama daldalaa bara {year} A.L.I. hanga Muddee {payment_deadline}tti akka ta'e isin beeksifna. Lakkoofsi heyyama daldalaa hin haaromfamne {unrenewed_license_count} dha.
    
            Yeroo kaa'ame keessatti heyyamni daldalaa hin haaromfamne bu'uura Labsii Lakkoofsa 980/2008, Keewwata 27(4)tiin tarkaanfiin seeraa kan irratti fudhatamu ta'uu isaa ni beeksifna.
    
            Waajjira Invastimantii fi Daldalaa Bulchiinsa Magaalaa Adaamaa.
    
            ማሳሰቢያ!
    
            ለአዳማ ከተማ አስተዳደር ነጋዴዎች በሙሉ
    
            አቶ/ወ/ሮ {owner_manager_name}፣
    
            የ{year} ዓ.ም. የንግድ ፈቃድ እድሳት እስከ ታህሣሥ {payment_deadline} ድረስ መሆኑን እናሳውቃለን። ያልታደሱ የንግድ ፈቃዶች ብዛት {unrenewed_license_count} ነው።
    
            በተቀመጠው የጊዜ ገደብ ውስጥ ያልታደሱ የንግድ ፈቃዶች በአዋጅ ቁጥር 980/2008 አንቀጽ 27(4) መሠረት እርምጃ የሚወሰድባቸው መሆኑን እናሳውቃለን።
    
            የአዳማ ከተማ ኢንቨስትመንትና ንግድ ጽ/ቤት።
            SMS,
    
    ], 



];
