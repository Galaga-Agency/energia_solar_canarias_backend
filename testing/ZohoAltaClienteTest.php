<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/services/ZohoAltaCliente.php';

/** Zoho simulado: estas pruebas no hacen ninguna llamada al CRM. */
class ZohoAltaClienteTest extends TestCase
{
    private const EMAIL = 'test.cliente@example.com';
    private const ID_APP = '2001';

    /** @var array<int, array> */
    private array $llamadas = [];

    private function alta(array $post, ?array $busqueda = null, ?array $porId = null, ?array $put = null): array
    {
        $this->llamadas = [];
        $zoho = function (array $body, string $metodo, string $endpoint, string $id, array $query) use ($post, $busqueda, $porId, $put) {
            $this->llamadas[] = compact('metodo', 'endpoint', 'id', 'body', 'query');
            return match (true) {
                $metodo === 'POST' => $post,
                $metodo === 'PUT' => $put ?? ['data' => [['status' => 'success']]],
                $endpoint === 'Clientes/search' => $busqueda,
                default => $porId,
            };
        };
        return (new ZohoAltaCliente($zoho))->crear(['data' => [[]]], self::EMAIL, self::ID_APP);
    }

    private function duplicado(string $campo = 'email'): array
    {
        return ['error' => true, 'message' => 'duplicate data', 'codigo' => 'DUPLICATE_DATA',
            'detalles' => ['api_name' => $campo, 'id' => '99']];
    }

    private function ficha(?string $idApp, string $email = self::EMAIL, string $id = '99'): array
    {
        return ['id' => $id, 'email' => $email, 'idApp' => $idApp];
    }

    private function metodos(): array
    {
        return array_column($this->llamadas, 'metodo');
    }

    public function testClienteNuevoSoloHaceElPost(): void
    {
        $r = $this->alta(['data' => [['status' => 'success']]]);
        $this->assertArrayNotHasKey('error', $r);
        $this->assertSame(['POST'], $this->metodos());
    }

    public function testMismoEmailYFichaLibreSeEnlazaSinPisarDatos(): void
    {
        $r = $this->alta($this->duplicado(), ['data' => [$this->ficha(null, 'Test.Cliente@Example.com')]]);
        $this->assertTrue($r['vinculado']);
        $this->assertSame(
            ['data' => [['id' => '99', 'idApp' => self::ID_APP, 'Usuario_en_la_app' => 'Activo']]],
            end($this->llamadas)['body']
        );
    }

    public function testReAltaDeUnUsuarioDadoDeBajaReutilizaSuFicha(): void
    {
        $r = $this->alta($this->duplicado(), ['data' => [$this->ficha('7', id: '50'), $this->ficha(self::ID_APP)]]);
        $this->assertTrue($r['vinculado']);
        $this->assertSame('99', end($this->llamadas)['id']);
    }

    public function testFichaDeOtroUsuarioNoSeToca(): void
    {
        $r = $this->alta($this->duplicado(), ['data' => [$this->ficha('7')]]);
        $this->assertSame(ZohoAltaCliente::YA_VINCULADO, $r['motivo']);
        $this->assertNotContains('PUT', $this->metodos());
    }

    public function testMismoNombrePeroOtroEmailNoSeEnlaza(): void
    {
        $r = $this->alta($this->duplicado('Account_Name'), null, ['data' => [$this->ficha(null, 'otra@example.com')]]);
        $this->assertSame(ZohoAltaCliente::DATO_REPETIDO, $r['motivo']);
        $this->assertSame('Account_Name', $r['campo']);
        $this->assertStringContainsString('Account_Name', $r['message']);
        $this->assertNotContains('PUT', $this->metodos());
    }

    public function testSiElBuscadorVaConRetrasoUsaElIdDelRechazo(): void
    {
        $this->assertTrue($this->alta($this->duplicado(), null, ['data' => [$this->ficha('')]])['vinculado']);
    }

    public function testVariasFichasConElMismoEmailNoSeAdivina(): void
    {
        $r = $this->alta($this->duplicado(), ['data' => [$this->ficha(null), $this->ficha(null, id: '50')]]);
        $this->assertSame(ZohoAltaCliente::VARIAS_FICHAS, $r['motivo']);
        $this->assertNotContains('PUT', $this->metodos());
    }

    public function testOtroErrorDeZohoNoSeConfundeConUnDuplicado(): void
    {
        $r = $this->alta(['error' => true, 'message' => 'Error en cURL: timeout']);
        $this->assertSame(ZohoAltaCliente::NO_DISPONIBLE, $r['motivo']);
        $this->assertSame(['POST'], $this->metodos());
    }

    public function testSiFallaElEnlaceNoSeDaPorBueno(): void
    {
        $r = $this->alta($this->duplicado(), ['data' => [$this->ficha(null)]], null, ['error' => true, 'message' => 'x']);
        $this->assertSame(ZohoAltaCliente::NO_DISPONIBLE, $r['motivo']);
    }
}
