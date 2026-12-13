<?php

return [
    // Enable only for the configured site. The Herd development database uses site 3.
    'karkloof_team_id' => env('KARKLOOF_INDEMNITY_TEAM_ID', env('APP_ENV') === 'local' ? 3 : null),
];
