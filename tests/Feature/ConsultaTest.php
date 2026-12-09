<?php

use App\Consultas\ConsultaSunat;
use App\Consultas\PadronRuc;
use App\Models\Cliente;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    config(['consultas.ruc_url' => '', 'consultas.apiperu.token' => '']); // sin relevo ni apiperu salvo en sus propias pruebas (no usar el .env)
    $this->local = new Cliente(['aplicacion' => 'panaderia', 'nombre' => 'Panadería Rosa', 'codigo' => 'panaderia-rosa']);
    $this->local->nuevaClave('clave-pan');
    $this->local->save();
});

function padronDePrueba(): string
{
    $archivo = tempnam(sys_get_temp_dir(), 'padron').'.txt';
    file_put_contents($archivo, mb_convert_encoding(
        "RUC|NOMBRE O RAZÓN SOCIAL|ESTADO DEL CONTRIBUYENTE|CONDICIÓN DE DOMICILIO|UBIGEO|TIPO DE VÍA|NOMBRE DE VÍA|CÓDIGO DE ZONA|TIPO DE ZONA|NÚMERO|INTERIOR|LOTE|DEPARTAMENTO|MANZANA|KILÓMETRO|\n".
        "20131312955|SUPERINTENDENCIA NACIONAL DE ADUANAS Y DE ADMINISTRACION TRIBUTARIA - SUNAT|ACTIVO|HABIDO|150101|AV.|GARCILASO DE LA VEGA|-|-|1472|-|-|-|-|-|\n".
        "10480048364|SULCA BASILIO ROBERTO CARLOS|ACTIVO|HABIDO|150132|JR.|LOS PANES|URB.|SAN JUAN|120|-|-|-|B|-|\n".
        "basura sin formato\n", 'ISO-8859-1', 'UTF-8'));

    return $archivo;
}

test('el padrón oficial se importa y responde RUC y DNI sin ir a SUNAT', function () {
    Http::fake(); // si consultara la web, la prueba lo notaría
    expect(app(PadronRuc::class)->importar(padronDePrueba()))->toBe(2);

    $r = $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertOk();
    expect($r->json())->toMatchArray([
        'razon_social' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS Y DE ADMINISTRACION TRIBUTARIA - SUNAT',
        'estado' => 'ACTIVO', 'condicion' => 'HABIDO', 'direccion' => 'AV. GARCILASO DE LA VEGA NRO. 1472', 'fuente' => 'padron',
    ]);
    $this->getJson('/api/v1/consultas/dni/48004836', ['Authorization' => 'Bearer clave-pan'])
        ->assertOk()->assertJson(['nombre_completo' => 'SULCA BASILIO ROBERTO CARLOS', 'ruc' => '10480048364']);
    Http::assertNothingSent();

    // Reimportar reemplaza el padrón completo (sin duplicar).
    expect(app(PadronRuc::class)->importar(padronDePrueba()))->toBe(2);
});

test('sin padrón consulta la página de SUNAT con una sesión nueva por intento', function () {
    $html = file_get_contents(base_path('tests/fixtures/sunat-ruc.html'));
    $sesiones = 0;
    Http::fake(function (Request $r) use ($html, &$sesiones) {
        if ($r->method() === 'GET') {
            $sesiones++;

            return Http::response('', 200, ['Set-Cookie' => "JSESSIONID=s{$sesiones}; Path=/"]);
        }
        parse_str($r->body(), $form);
        if ($form['accion'] === 'consPorRazonSoc') {
            return Http::response('<input type="hidden" name="numRnd" value="123">');
        }

        // La primera sesión falla como lo hacía SUNAT; la segunda responde bien.
        return $sesiones === 1 ? Http::response('<html>error</html>') : Http::response($html);
    });

    $datos = app(ConsultaSunat::class)->ruc('20131312955');
    expect($sesiones)->toBe(2)
        ->and($datos['razon_social'])->toBe('SUPERINTENDENCIA NACIONAL DE ADUANAS Y DE ADMINISTRACION TRIBUTARIA - SUNAT')
        ->and($datos['estado'])->toBe('ACTIVO')
        ->and($datos['direccion'])->toBe('AV. GARCILASO DE LA VEGA NRO. 1472')
        ->and($datos['departamento'])->toBe('LIMA')
        ->and($datos['agente_retencion'])->toBeTrue();

    // Cada sesión lleva solo su propia cookie (el bug del servicio anterior: las acumulaba).
    Http::assertSent(fn (Request $r) => ! str_contains($r->header('Cookie')[0] ?? '', 's1') || ! str_contains($r->header('Cookie')[0] ?? '', 's2'));
});

test('si SUNAT no responde se informa 503 para reintentar, no "no existe"', function () {
    Http::fake(fn () => Http::response('Just a moment...', 403));
    $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertStatus(503);
});

test('RUC por el relevo peru-consult: reintenta su 400 intermitente y adapta los datos', function () {
    config(['consultas.ruc_url' => 'https://relevo.test/public/api/v1/ruc/{ruc}?token=abc']);
    $intentos = 0;
    Http::fake(function (Request $r) use (&$intentos) {
        if (! str_starts_with($r->url(), 'https://relevo.test/public/api/v1/ruc/20131312955?token=abc')) {
            return Http::response('no debería consultar SUNAT', 500);
        }

        return ++$intentos === 1 ? Http::response('<!-- (400 Bad Request) -->', 400) : Http::response([
            'ruc' => '20131312955', 'razonSocial' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS', 'nombreComercial' => '-',
            'tipo' => 'INSTITUCIONES PUBLICAS', 'estado' => 'ACTIVO', 'condicion' => 'HABIDO',
            'direccion' => 'AV. GARCILASO DE LA VEGA NRO. 1472', 'departamento' => 'LIMA', 'provincia' => 'LIMA', 'distrito' => 'LIMA',
            'actEconomicas' => ['Principal - 8411 - ACTIVIDADES DE LA ADMINISTRACIÓN PÚBLICA'], 'cpeElectronico' => ['FACTURA (desde 01/01/2014)'],
            'padrones' => ['Incorporado al Régimen de Agentes de Retención de IGV'],
        ]);
    });

    $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertOk()->assertJson([
        'razon_social' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS', 'nombre_comercial' => '', 'distrito' => 'LIMA',
        'agente_retencion' => true, 'fuente' => 'relevo',
    ]);
    expect($intentos)->toBe(2);
    $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertOk();
    expect($intentos)->toBe(2); // la segunda vez sale de la caché
});

test('si el relevo no da datos se sigue con SUNAT (su 400 no significa "no existe")', function () {
    config(['consultas.ruc_url' => 'https://relevo.test/ruc/{ruc}?token=abc']);
    $relevo = 0;
    Http::fake(function (Request $r) use (&$relevo) {
        if (str_contains($r->url(), 'relevo.test')) {
            $relevo++;

            return Http::response('', 400);
        }

        return Http::response('Just a moment...', 403);
    });
    $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertStatus(503);
    expect($relevo)->toBe(5);
});

test('token del relevo rechazado: no insiste', function () {
    config(['consultas.ruc_url' => 'https://relevo.test/ruc/{ruc}?token=malo']);
    $relevo = 0;
    Http::fake(function (Request $r) use (&$relevo) {
        if (str_contains($r->url(), 'relevo.test')) {
            $relevo++;

            return Http::response('This action needs a valid token!', 403);
        }

        return Http::response('Just a moment...', 403);
    });
    $this->getJson('/api/v1/consultas/ruc/20131312955', ['Authorization' => 'Bearer clave-pan'])->assertStatus(503);
    expect($relevo)->toBe(1);
});

test('valida el número y exige una clave', function () {
    $this->getJson('/api/v1/consultas/ruc/20131312955')->assertUnauthorized();
    $this->getJson('/api/v1/consultas/ruc/20131312956', ['Authorization' => 'Bearer clave-pan'])->assertUnprocessable();
    $this->getJson('/api/v1/consultas/dni/123', ['Authorization' => 'Bearer clave-pan'])->assertUnprocessable();
});

test('DNI con proveedor configurado (RENIEC)', function () {
    config(['consultas.dni_url' => 'https://proveedor.test/dni/{dni}', 'consultas.dni_token' => 'x']);
    Http::fake(['proveedor.test/*' => Http::response(['first_name' => 'ANA MARIA', 'first_last_name' => 'QUISPE', 'second_last_name' => 'MAMANI'])]);
    $this->getJson('/api/v1/consultas/dni/12345678', ['Authorization' => 'Bearer clave-pan'])
        ->assertOk()->assertJson(['nombre_completo' => 'QUISPE MAMANI ANA MARIA', 'nombres' => 'ANA MARIA', 'fuente' => 'reniec']);
});

// ---------------------------------------------------------------- apiperu.pe

function respuestaApiPeru(): array
{
    return ['success' => true, 'message' => 'exito', 'data' => [
        'numero' => '27427864', 'nombre_completo' => 'CASTILLO TERRONES, JOSE PEDRO', 'nombres' => 'JOSE PEDRO',
        'apellido_paterno' => 'CASTILLO', 'apellido_materno' => 'TERRONES', 'codigo_verificacion' => 7,
    ]];
}

test('DNI en apiperu: se guarda y la siguiente consulta no gasta el plan', function () {
    config(['consultas.apiperu.token' => 'llave-secreta', 'consultas.apiperu.url' => 'https://api.apiperu.pe/dni']);
    Http::fake(['api.apiperu.pe/*' => Http::response(respuestaApiPeru())]);

    $this->getJson('/api/v1/consultas/dni/27427864', ['Authorization' => 'Bearer clave-pan'])->assertOk()
        ->assertJson(['nombre_completo' => 'CASTILLO TERRONES JOSE PEDRO', 'nombres' => 'JOSE PEDRO', 'apellido_paterno' => 'CASTILLO', 'fuente' => 'apiperu']);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['dni'] === '27427864'
        && $r->hasHeader('Authorization', 'Bearer llave-secreta'));

    Cache::flush(); // aunque se borre la caché, queda en personas_dni
    $this->getJson('/api/v1/consultas/dni/27427864', ['Authorization' => 'Bearer clave-pan'])->assertOk()
        ->assertJson(['nombre_completo' => 'CASTILLO TERRONES JOSE PEDRO']);
    Http::assertSentCount(1);
    $this->assertDatabaseHas('consultas_externas', ['documento' => '27427864', 'resultado' => 'encontrado', 'consultante' => 'cliente:'.$this->local->id]);
});

test('el padrón local responde antes que apiperu', function () {
    config(['consultas.apiperu.token' => 'llave-secreta']);
    Http::fake();
    app(PadronRuc::class)->importar(padronDePrueba());
    $this->getJson('/api/v1/consultas/dni/48004836', ['Authorization' => 'Bearer clave-pan'])->assertOk()
        ->assertJson(['nombre_completo' => 'SULCA BASILIO ROBERTO CARLOS']);
    Http::assertNothingSent();
});

test('DNI inexistente en apiperu: 404 sin ir a SUNAT', function () {
    config(['consultas.apiperu.token' => 'llave-secreta']);
    Http::fake(['api.apiperu.pe/*' => Http::response(['success' => false, 'message' => 'No se encontraron resultados'], 404)]);
    $this->getJson('/api/v1/consultas/dni/11111111', ['Authorization' => 'Bearer clave-pan'])->assertNotFound();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('consultas_externas', ['documento' => '11111111', 'resultado' => 'no_existe']);
});

test('con el tope mensual alcanzado no se llama a apiperu', function () {
    config(['consultas.apiperu.token' => 'llave-secreta', 'consultas.apiperu.limite_mes' => 2]);
    DB::table('consultas_externas')->insert([
        ['proveedor' => 'apiperu', 'documento' => '1', 'resultado' => 'encontrado', 'consultante' => '', 'created_at' => now()],
        ['proveedor' => 'apiperu', 'documento' => '2', 'resultado' => 'encontrado', 'consultante' => '', 'created_at' => now()],
    ]);
    Http::fake(fn (Request $r) => str_contains($r->url(), 'apiperu') ? Http::response(respuestaApiPeru()) : Http::response('', 500));
    $this->getJson('/api/v1/consultas/dni/27427864', ['Authorization' => 'Bearer clave-pan'])->assertNotFound();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'apiperu'));
});

test('llave inválida de apiperu no se toma como DNI inexistente', function () {
    config(['consultas.apiperu.token' => 'llave-mala']);
    Http::fake(fn (Request $r) => str_contains($r->url(), 'apiperu')
        ? Http::response(['success' => false, 'message' => 'Token inválido o no autenticado'], 404)
        : Http::response('', 500));
    $this->getJson('/api/v1/consultas/dni/27427864', ['Authorization' => 'Bearer clave-pan'])->assertNotFound();
    $this->assertDatabaseHas('consultas_externas', ['documento' => '27427864', 'resultado' => 'error']);
    // Siguió con las otras fuentes (SUNAT), no se quedó en «no existe».
    Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'apiperu'));
});
