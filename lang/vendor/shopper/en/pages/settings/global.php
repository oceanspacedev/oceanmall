<?php

declare(strict_types=1);

// OceanMall additions merged on top of Shopper's English strings.
return [
    'location' => [
        'shipping_origin' => 'Shipping origin',
        'shipping_origin_summary' => 'Where parcels leave this warehouse. Coordinates are used by couriers that need a pickup point; provider origin IDs appear only while such a shipping provider is configured.',
        'shipping_origin_id' => ':provider origin ID',
        'shipping_origin_helper' => 'Area ID from the :provider destination search. Required so checkout shows :provider rates from this warehouse. Leave empty to auto-fill from the location address.',
        'latitude_helper' => 'Warehouse latitude, for couriers that need a pickup point. Example: -6.7366. A point copied from Google Maps ("-6.7366, 108.5414") can be pasted here: the longitude fills itself.',
        'longitude_helper' => 'Warehouse longitude, for couriers that need a pickup point. Example: 108.5414',
        'latitude_required_helper' => 'Required: the active shipping provider quotes and collects parcels from this point. Without coordinates shoppers are offered no courier. Example: -6.7366. A point copied from Google Maps ("-6.7366, 108.5414") can be pasted here: the longitude fills itself.',
        'longitude_required_helper' => 'Required together with the latitude. Example: 108.5414',
        'latitude_invalid' => 'The latitude must be decimal degrees between -90 and 90. Example: -6.7366',
        'longitude_invalid' => 'The longitude must be decimal degrees between -180 and 180. Example: 108.5414',
        'pin_point_incomplete' => 'Fill in both the latitude and the longitude, or leave both empty.',
    ],
];
