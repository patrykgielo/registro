<?php

// Messages of the custom rule objects in app/Rules (they call $fail(__('rules.…'))).
return [
    'nip' => [
        'length' => 'NIP must consist of 10 digits.',
        'digits' => 'NIP may only contain digits.',
        'checksum' => 'Invalid NIP number (checksum error).',
    ],
    'pesel' => [
        'length' => 'PESEL must consist of 11 digits.',
        'checksum' => 'Invalid PESEL number (checksum error).',
    ],
    'link_ref' => [
        'foreign' => 'Pick a target from the suggestions list.',
    ],
    'link_target' => [
        'invalid' => 'Enter a page address (https://…), a path (e.g. /wypozyczalnia), an #anchor, mailto: or tel: (no spaces).',
        'too_long' => 'The link may be at most :max characters long.',
    ],
    'regon' => [
        'length' => 'REGON must consist of 9 or 14 digits.',
        'checksum' => 'Invalid REGON number (checksum error).',
    ],
    'logo_image' => [
        'max_size' => 'The logo may be at most :max. This file is larger — reduce its size and upload it again.',
        'unreadable' => 'This file could not be read. Choose it again and save once more.',
        'signature' => 'The logo must be an SVG file or a genuine PNG, WebP or JPEG image. The content of this file does not match any of these types.',
    ],
];
