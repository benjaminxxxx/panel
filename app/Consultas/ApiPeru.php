<?php

namespace App\Consultas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * apiperu.pe: nombres de RENIEC por DNI (POST /dni {"dni": "12345678"}, Bearer APIPERU_TOKEN).
 *
 * Es de pago por consulta (plan gratuito: 100 al mes), así que solo se llama cuando el DNI no está
 * en personas_dni ni en el padrón, y nunca más allá del tope mensual. Lo encontrado se guarda en
 * personas_dni para siempre.
 */
class ApiPeru
{
    public const PROVEEDOR = 'apiperu';

    public function configurado(): bool
    {
        return (string) config('consultas.apiperu.token') !== '';
    }

    public function usadasEsteMes(): int
    {
        return DB::table('consultas_externas')->where('proveedor', self::PROVEEDOR)
            ->where('created_at', '>=', now()->startOfMonth())->count();
    }

    public function disponibles(): ?int
    {
        $limite = (int) config('consultas.apiperu.limite_mes');

        return $limite > 0 ? max(0, $limite - $this->usadasEsteMes()) : null;
    }

    /**
     * @return array<string, string>|false|null datos · false = no existe · null = no se pudo preguntar
     *                                          (sin llave, tope alcanzado, caído): seguir con otras fuentes
     */
    public function dni(string $dni, string $consultante = ''): array|false|null
    {
        if (! $this->configurado()) {
            return null;
        }
        if ($this->disponibles() === 0) {
            Log::warning('apiperu: se alcanzó el tope mensual de consultas', ['limite' => config('consultas.apiperu.limite_mes')]);

            return null;
        }
        try {
            $r = Http::timeout(15)->acceptJson()->asJson()->withToken((string) config('consultas.apiperu.token'))
                ->post((string) config('consultas.apiperu.url'), ['dni' => $dni]);
        } catch (ConnectionException $e) {
            Log::warning('apiperu: sin respuesta', ['error' => $e->getMessage()]);

            return null;
        }
        $j = $r->json();
        $datos = is_array($j) && ($j['success'] ?? false) && is_array($j['data'] ?? null) ? $j['data'] : null;

        if ($r->successful() && $datos && trim((string) ($datos['nombres'] ?? $datos['nombre_completo'] ?? '')) !== '') {
            $this->registrar($dni, 'encontrado', $consultante);

            return [
                'nombres' => trim((string) ($datos['nombres'] ?? '')),
                'apellido_paterno' => trim((string) ($datos['apellido_paterno'] ?? '')),
                'apellido_materno' => trim((string) ($datos['apellido_materno'] ?? '')),
                'nombre_completo' => trim((string) ($datos['nombre_completo'] ?? '')),
            ];
        }

        // apiperu responde 404 tanto si el DNI no existe como si la llave es inválida: se distingue
        // por el mensaje para no dar por "inexistente" un DNI real cuando el problema es la llave.
        $mensaje = mb_strtolower(is_array($j) ? (string) ($j['message'] ?? '') : '');
        $credenciales = in_array($r->status(), [401, 402, 403, 429], true)
            || preg_match('/token|credencial|autentic|autoriz|api ?key|plan|l[ií]mite|saldo/u', $mensaje);
        if ($r->status() === 404 && ! $credenciales) {
            $this->registrar($dni, 'no_existe', $consultante);

            return false;
        }
        $this->registrar($dni, 'error', $consultante);
        Log::error('apiperu: respuesta inesperada', ['status' => $r->status(), 'mensaje' => $mensaje]);

        return null;
    }

    private function registrar(string $dni, string $resultado, string $consultante): void
    {
        DB::table('consultas_externas')->insert([
            'proveedor' => self::PROVEEDOR, 'documento' => $dni, 'resultado' => $resultado,
            'consultante' => mb_substr($consultante, 0, 60), 'created_at' => now(),
        ]);
    }
}
