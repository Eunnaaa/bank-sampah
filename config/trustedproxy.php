<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Proxy atau load balancer yang header X-Forwarded-* miliknya dipercaya.
    | Isi dengan daftar IP/CIDR dipisah koma, atau "*" untuk memercayai proxy
    | mana pun yang meneruskan permintaan. Biarkan kosong bila aplikasi
    | menerima permintaan langsung dari internet.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
