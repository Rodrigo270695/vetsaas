<?php

declare(strict_types=1);

use App\Models\ConsultaCargo;
use App\Models\ConsultaCargoLinea;
use App\Support\Venta\AdelantoGroomingEnLineas;
use Illuminate\Support\Collection;

it('detecta adelanto ya repartido en descuento_monto sin línea de cargo', function (): void {
    $lineas = [
        ['precio_lista' => '40.00', 'cantidad' => '1', 'descuento_monto' => '50.00'],
    ];

    $reflejado = AdelantoGroomingEnLineas::montoReflejado(
        $lineas,
        50.0,
        18.0,
        new Collection,
    );

    expect($reflejado)->toBe(50.0);
});

it('no cuenta el descuento de pre-cuenta como adelanto', function (): void {
    $cargo = new ConsultaCargo([
        'subtotal_sin_igv' => '25.42',
        'igv_importe' => '4.58',
        'total' => '30.00',
    ]);
    $cargo->setRelation('lineas', collect([
        new ConsultaCargoLinea([
            'cantidad' => '1.0000',
            'precio_unitario' => '40.0000',
            'descuento_importe' => '10.00',
        ]),
    ]));

    $linea = new ConsultaCargoLinea([
        'id' => 'linea-1',
        'descuento_importe' => '10.00',
    ]);
    $linea->setRelation('cargo', $cargo);

    $payload = [
        [
            'consulta_cargo_linea_id' => 'linea-1',
            'precio_lista' => '40.00',
            'cantidad' => '1',
            'descuento_monto' => '35.00',
        ],
    ];

    $reflejado = AdelantoGroomingEnLineas::montoReflejado(
        $payload,
        50.0,
        18.0,
        collect(['linea-1' => $linea]),
    );

    expect($reflejado)->toBe(25.0);
});