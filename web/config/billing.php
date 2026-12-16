<?php

return [
    // Jobs imported from Glide are billed by this app only for periods starting on or after this day
    // (Glide made the earlier lines). Set it to the switch-over day when the data is refreshed.
    'start_date' => env('BILLING_START_DATE', '2026-12-17'),

    // Who gets the 8 AM "Invoice Summary for Today" email. Blank = every active person with Edit access to Accounts.
    'summary_to' => env('BILLING_SUMMARY_TO', ''),
];
