<?php

/*
| Surcharge partielle : les autres clés gardent les valeurs du paquet Sanctum
| (fusion via mergeConfigFrom).
*/
return [
    // Durée de vie des jetons API en minutes (défaut : 30 jours). Sans limite,
    // un jeton volé ou oublié sur un téléphone resterait valable à vie.
    'expiration' => (int) env('SANCTUM_EXPIRATION', 60 * 24 * 30),
];
