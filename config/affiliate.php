<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Fakturační hranice
    |--------------------------------------------------------------------------
    |
    | Výchozí částka, od které si partner může odměny vyfakturovat. Použije se
    | u partnerů, kteří nemají vlastní hodnotu ve sloupci
    | users.affiliate_payout_threshold. Klíč je měna odměn partnera.
    |
    */

    'payout_threshold' => [
        'CZK' => (float) env('AFFILIATE_PAYOUT_THRESHOLD_CZK', 1000),
        'EUR' => (float) env('AFFILIATE_PAYOUT_THRESHOLD_EUR', 40),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fakturace odměn
    |--------------------------------------------------------------------------
    |
    | Odběratel, splatnost a sazba DPH v bloku "Jak fakturovat odměny"
    | v affiliate sekci partnera. Odměny jsou bez DPH: plátce DPH v ČR
    | k nim připočte sazbu níže, plátce z jiné země EU fakturuje
    | v režimu přenesení daňové povinnosti. Stát je v překladech.
    |
    */

    'invoice' => [
        'billing' => [
            'name' => 'Lukáš Šlehofer',
            'street' => 'Kurzova 2222/16',
            'city' => '155 00 Praha 5',
            'company_id' => '66899095',
            'vat_id' => 'CZ7912150191',
        ],
        'due_days' => 14,
        'vat_rate' => 21,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatické e-maily
    |--------------------------------------------------------------------------
    |
    | Přepínače pro jednotlivé automatické maily partnerům. Slouží hlavně
    | k rychlému vypnutí bez deploye, pokud by něco odcházelo špatně.
    |
    */

    'emails' => [
        'code_used' => (bool) env('AFFILIATE_EMAIL_CODE_USED', true),
        'monthly_summary' => (bool) env('AFFILIATE_EMAIL_MONTHLY_SUMMARY', true),
        'payout_threshold' => (bool) env('AFFILIATE_EMAIL_PAYOUT_THRESHOLD', true),
    ],

];
