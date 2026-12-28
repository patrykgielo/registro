<?php

return [
    /*
     * How many "new inquiry" e-mails may go out. The inquiry itself is always saved and the panel
     * stays the place to read it; this only keeps a flood of forms from becoming a flood of mail.
     * The stack caps cover all companies of one installation together.
     */
    'notice_caps' => [
        'organization_per_hour' => 20,
        'organization_per_day' => 100,
        'stack_per_hour' => 200,
        'stack_per_day' => 1000,
    ],
];
