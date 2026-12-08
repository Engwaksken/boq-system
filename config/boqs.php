<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Daily workflow
    |--------------------------------------------------------------------------
    |
    | deadline_warning_days: an active or draft project whose expected completion
    | date falls within this many days (today included) is flagged as due soon on
    | the dashboard, the project list and the project deadline badge.
    |
    | price_change_days: how far back the dashboard looks for supplier price changes.
    |
    */

    'deadline_warning_days' => max(1, (int) env('BOQ_DEADLINE_WARNING_DAYS', 7)),

    'price_change_days' => 7,

];
