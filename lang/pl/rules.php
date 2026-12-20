<?php

// Messages of the custom rule objects in app/Rules (they call $fail(__('rules.…'))).
return [
    'nip' => [
        'length' => 'NIP musi składać się z 10 cyfr.',
        'digits' => 'NIP może zawierać tylko cyfry.',
        'checksum' => 'Nieprawidłowy numer NIP (błąd sumy kontrolnej).',
    ],
    'pesel' => [
        'length' => 'PESEL musi składać się z 11 cyfr.',
        'checksum' => 'Nieprawidłowy numer PESEL (błąd sumy kontrolnej).',
    ],
    'link_target' => [
        'invalid' => 'Wpisz adres strony (https://…), ścieżkę (np. /wypozyczalnia), #kotwicę, mailto: albo tel: (bez spacji).',
        'too_long' => 'Adres linku może mieć najwyżej :max znaków.',
    ],
    'regon' => [
        'length' => 'REGON musi składać się z 9 lub 14 cyfr.',
        'checksum' => 'Nieprawidłowy numer REGON (błąd sumy kontrolnej).',
    ],
    'logo_image' => [
        'signature' => 'Logo musi być plikiem SVG albo prawdziwym obrazem PNG, WebP lub JPEG. Zawartość tego pliku nie pasuje do żadnego z tych typów.',
    ],
];
