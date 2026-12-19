<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Documento;
use App\Models\MovimientoCuenta;
use App\Models\SerialProducto;
use App\Models\User;
use App\Services\Ia\LectorComprobante;
use App\Services\Ia\LectorSeriales;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Ronda 2 del lector (adenda v2): comprobante en PDF (texto directo o vision), datos extra sin cuentas completas,
 * expediente de documentos y seriales desde foto/PDF. NVIDIA nunca se llama de verdad: Http::fake.
 * Las pruebas de PDF necesitan poppler-utils (pdftotext/pdftoppm); sin el binario se saltan (no fallan).
 * Datos del caso Bank of America anonimizados (sin el correo real).
 */
class OcrV2ExpedienteTest extends TestCase
{
    private const KEY = 'nvapi-clave-secreta-de-prueba';

    private User $operador;

    private User $admin;

    private Cliente $cliente;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $migraciones = collect(glob(database_path('migrations/*.php')))
            ->reject(fn ($p) => str_contains($p, 'replace_procesado_con_estado_en_prospectos_200k'))
            ->values()->all();
        Artisan::call('migrate', ['--path' => $migraciones, '--realpath' => true]);

        Storage::fake('public');
        $this->operador = User::factory()->create(['es_admin' => false]);
        $this->admin = User::factory()->create(['es_admin' => true]);
        $this->cliente = Cliente::create(['nombre' => 'Cliente Demo', 'telefono' => '+584141234567']);
        $this->tmp = sys_get_temp_dir().'/kredix-ocr-v2-'.uniqid();
        @mkdir($this->tmp, 0777, true);

        config([
            'ia.api_key' => self::KEY,
            'ia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'ia.ocr_comprobantes' => true,
            'ia.modelo_vision' => 'meta/llama-3.2-11b-vision-instruct',
            'ia.modelo_texto' => null,
        ]);
    }

    // --- fixtures generadas ------------------------------------------------------------------------------------

    private function requierePoppler(string $binario): void
    {
        if (trim((string) shell_exec('command -v '.$binario)) === '') {
            $this->markTestSkipped("{$binario} (poppler-utils) no está instalado");
        }
    }

    /** PDF con texto, como el de Bank of America (dompdf). */
    private function pdfTexto(array $lineas, string $nombre = 'comprobante.pdf'): UploadedFile
    {
        $html = '<html><body>'.implode('', array_map(fn ($l) => '<p>'.e($l).'</p>', $lineas)).'</body></html>';
        $ruta = $this->tmp.'/'.$nombre;
        file_put_contents($ruta, Pdf::loadHTML($html)->output());

        return new UploadedFile($ruta, $nombre, 'application/pdf', null, true);
    }

    /** PDF escaneado: una sola imagen JPEG, sin texto. */
    private function pdfEscaneado(string $nombre = 'escaneado.pdf'): UploadedFile
    {
        $img = imagecreatetruecolor(600, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 50, 50, 550, 120, imagecolorallocate($img, 20, 20, 20));
        ob_start();
        imagejpeg($img, null, 80);
        $jpg = (string) ob_get_clean();

        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>',
            "<< /Type /XObject /Subtype /Image /Width 600 /Height 800 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($jpg)." >>\nstream\n{$jpg}\nendstream",
            "<< /Length 31 >>\nstream\nq 600 0 0 800 0 0 cm /Im0 Do Q\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $i => $o) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objetos) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= 'trailer << /Size '.(count($objetos) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

        $ruta = $this->tmp.'/'.$nombre;
        file_put_contents($ruta, $pdf);

        return new UploadedFile($ruta, $nombre, 'application/pdf', null, true);
    }

    private const BOFA = ['Éxito', 'Su pago fue enviado', 'A', 'DAVID CHEEIN demo@example.com', 'Inscrito como DAVID CHEEIN', 'Desde', 'Adv SafeBalance Banking - 0425',
        'Cantidad', '$150.00', 'Fecha', 'dic 19, 2026', 'Mensaje', 'Pago', 'Número de confirmación', 'x7v32pv9n', 'Bank of America'];

    private function fakeModelo(string $contenido): void
    {
        Http::fake(['integrate.api.nvidia.com/*' => Http::response([
            'model' => 'meta/llama-3.2-11b-vision-instruct',
            'choices' => [['message' => ['content' => $contenido]]],
        ])]);
    }

    private function cargo(int $cantidad, string $descripcion = 'GARMIN FORERUNNER 265'): MovimientoCuenta
    {
        return MovimientoCuenta::create([
            'cliente_id' => $this->cliente->id, 'fecha' => '2026-12-19', 'tipo' => 'cargo', 'descripcion' => $descripcion,
            'cantidad' => $cantidad, 'precio_unitario' => 100, 'moneda' => 'usd', 'monto' => 100 * $cantidad, 'registrado_por' => $this->admin->id,
        ]);
    }

    // --- 1. Comprobante en PDF --------------------------------------------------------------------------------

    public function test_pdf_con_texto_de_bank_of_america_se_lee_sin_llamar_a_la_ia(): void
    {
        $this->requierePoppler('pdftotext');
        Http::fake();
        config(['ia.api_key' => null]); // el texto del PDF no necesita key

        $this->actingAs($this->operador)->post('/movimientos/leer-comprobante', ['comprobante' => $this->pdfTexto(self::BOFA)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('disponible', true)
            ->assertJsonPath('lectura.fuente', 'texto_pdf')
            ->assertJsonPath('lectura.metodo', 'zelle')
            ->assertJsonPath('lectura.moneda', 'USD')
            ->assertJsonPath('lectura.monto_usd', 150)
            ->assertJsonPath('lectura.referencia', 'x7v32pv9n')
            ->assertJsonPath('lectura.fecha', '2026-12-19')
            ->assertJsonPath('lectura.cuenta_origen', '0425')
            ->assertJsonPath('lectura.destinatario', 'DAVID CHEEIN')
            ->assertJsonPath('lectura.mensaje', 'Pago')
            ->assertJsonPath('lectura.plataforma', 'Bank of America')
            ->assertJsonPath('lectura.confianza', 'alta')
            ->assertJsonPath('lectura.revisar', []);

        Http::assertNothingSent();
    }

    public function test_pdf_escaneado_va_por_vision_con_la_primera_pagina_como_imagen(): void
    {
        $this->requierePoppler('pdftoppm');
        $this->fakeModelo('{"plataforma":"Bank of America","metodo":"zelle","monto":"150.00","moneda":"USD","referencia":"x7v32pv9n","fecha":"2026-12-19","cuenta_origen":"Adv SafeBalance Banking - 0425","confianza":"alta"}');

        $this->actingAs($this->operador)->post('/movimientos/leer-comprobante', ['comprobante' => $this->pdfEscaneado()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('lectura.fuente', 'vision_pdf')
            ->assertJsonPath('lectura.monto_usd', 150)
            ->assertJsonPath('lectura.cuenta_origen', '0425');

        Http::assertSent(fn (Request $r) => str_starts_with($r['messages'][0]['content'][0]['image_url']['url'], 'data:image/jpeg;base64,'));
    }

    public function test_pdf_con_texto_incompleto_usa_el_modelo_de_texto_y_respeta_lo_que_leyo_el_parser(): void
    {
        $this->requierePoppler('pdftotext');
        config(['ia.modelo_texto' => 'meta/llama-3.3-70b-instruct']);
        $this->fakeModelo('{"metodo":"transferencia","monto":"999","moneda":"USD","referencia":"0001234567","plataforma":"Banco Demo","confianza":"media"}');

        // sin etiqueta de referencia: el parser saca el monto, el modelo de texto la referencia
        $this->actingAs($this->operador)->post('/movimientos/leer-comprobante', [
            'comprobante' => $this->pdfTexto(['Banco Demo', 'Operación exitosa 0001234567', 'Monto', '$40.00', 'Fecha', '18/12/2026']),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('lectura.fuente', 'texto_pdf_ia')
            ->assertJsonPath('lectura.monto_usd', 40)
            ->assertJsonPath('lectura.referencia', '0001234567');

        Http::assertSent(fn (Request $r) => is_string($r['messages'][0]['content']) && str_contains($r['messages'][0]['content'], 'Texto del comprobante'));
    }

    public function test_la_vision_nunca_deja_cuentas_completas_ni_cedulas_ni_correos(): void
    {
        $l = LectorComprobante::interpretar('{"metodo":"pago_movil","monto":"75.180,43","moneda":"VES","referencia":"001234",'
            .'"remitente":"JUAN PEREZ V-12.345.678 juan@demo.com","cuenta_origen":"0102-0123-45-0001234567",'
            .'"destinatario":"TIENDA DEMO 0414-555-1234","mensaje":"cuota 3 cta 01020123450001234567","hora":"3:05 p. m."}');

        $this->assertSame('JUAN PEREZ', $l['remitente']);
        $this->assertSame('4567', $l['cuenta_origen']);
        $this->assertSame('TIENDA DEMO …1234', $l['destinatario']);
        $this->assertSame('cuota 3 cta …4567', $l['mensaje']);
        $this->assertSame('15:05', $l['hora']);
        $this->assertStringNotContainsString('12345678', json_encode($l));
        $this->assertStringNotContainsString('0001234567', json_encode($l));
    }

    public function test_lectura_ia_guardada_se_vuelve_a_limpiar_en_el_servidor(): void
    {
        $this->actingAs($this->operador)->post('/movimientos', [
            'cliente_id' => $this->cliente->id, 'tipo' => 'abono', 'fecha' => '2026-12-19', 'descripcion' => 'Abono',
            'monto' => 150, 'metodo_pago' => 'zelle', 'referencia' => 'x7v32pv9n', 'comentario' => 'Pendiente de validación',
            // el navegador declara la lectura: aunque traiga datos completos, se guardan recortados
            'lectura_ia' => json_encode(['metodo' => 'zelle', 'monto' => 150, 'monto_usd' => 150, 'referencia' => 'x7v32pv9n', 'fecha' => '2026-12-19',
                'remitente' => 'ANA V12345678 ana@demo.com', 'cuenta_origen' => '1234567890120425', 'destinatario' => 'DAVID CHEEIN', 'mensaje' => 'Pago', 'fuente' => 'texto_pdf']),
        ])->assertSessionHasNoErrors();

        $leido = MovimientoCuenta::where('tipo', 'abono')->firstOrFail()->lectura_ia['leido'];
        $this->assertSame('0425', $leido['cuenta_origen']);
        $this->assertSame('ANA', $leido['remitente']);
        $this->assertSame('DAVID CHEEIN', $leido['destinatario']);
        $this->assertSame('texto_pdf', $leido['fuente']);
        $crudo = (string) DB::table('movimientos_cuenta')->value('lectura_ia');
        $this->assertStringNotContainsString('1234567890120425', $crudo);
        $this->assertStringNotContainsString('12345678', $crudo);
        $this->assertStringNotContainsString('ana@demo.com', $crudo);
    }

    public function test_el_abono_acepta_comprobante_pdf_y_lo_guarda_tal_cual(): void
    {
        $this->requierePoppler('pdftotext');
        $this->actingAs($this->operador)->post('/movimientos', [
            'cliente_id' => $this->cliente->id, 'tipo' => 'abono', 'fecha' => '2026-12-19', 'descripcion' => 'Abono',
            'monto' => 150, 'metodo_pago' => 'zelle', 'referencia' => 'x7v32pv9n', 'comentario' => 'ok',
            'comprobante' => $this->pdfTexto(self::BOFA),
        ])->assertSessionHasNoErrors();

        $abono = MovimientoCuenta::where('tipo', 'abono')->firstOrFail();
        $this->assertSame('application/pdf', $abono->getFirstMedia('comprobantes')->mime_type);
        $this->assertSame('pendiente', $abono->estado_validacion);

        $this->actingAs($this->operador)->get("/clientes/{$this->cliente->id}")->assertInertia(fn ($p) => $p
            ->where('movimientos.0.comprobante_es_pdf', true)
            ->where('documentos.0.origen', 'abono')
            ->where('documentos.0.es_pdf', true));
    }

    // --- 2. Expediente de documentos --------------------------------------------------------------------------

    public function test_cualquier_usuario_sube_varios_documentos_con_tipo_y_nota(): void
    {
        $compra = $this->cargo(1, 'BICICLETA DEMO');

        $this->actingAs($this->operador)->post("/clientes/{$this->cliente->id}/documentos", [
            'archivos' => [UploadedFile::fake()->image('contrato.jpg', 1200, 1600), UploadedFile::fake()->create('pagare.pdf', 300, 'application/pdf')],
            'tipo' => 'contrato_pagare', 'nota' => 'Firmado en tienda', 'movimiento_cuenta_id' => $compra->id,
        ])->assertSessionHasNoErrors();

        $docs = Documento::orderBy('id')->get();
        $this->assertCount(2, $docs);
        $this->assertSame(['contrato_pagare', 'contrato_pagare'], $docs->pluck('tipo')->all());
        $this->assertSame($compra->id, $docs[0]->movimiento_cuenta_id);
        $this->assertSame($this->operador->id, $docs[0]->subido_por);
        $this->assertNotNull($docs[0]->getFirstMedia('archivo'));
        $this->assertSame(2, Activity::where('description', 'documento_subido')->count());

        $this->actingAs($this->operador)->get("/clientes/{$this->cliente->id}")->assertInertia(fn ($p) => $p
            ->has('documentos', 2)
            ->where('documentos.0.tipo_etiqueta', 'Contrato o pagaré')
            ->where('documentos.0.grupo', 'm'.$compra->id)
            ->where('documentos.0.eliminable', false)
            ->where('lectorIa', true));
    }

    public function test_validaciones_del_expediente(): void
    {
        $otro = Cliente::create(['nombre' => 'Otro Cliente']);
        $ajeno = MovimientoCuenta::create(['cliente_id' => $otro->id, 'fecha' => '2026-12-19', 'tipo' => 'cargo', 'descripcion' => 'X', 'cantidad' => 1, 'precio_unitario' => 1, 'monto' => 1, 'moneda' => 'usd', 'registrado_por' => $this->admin->id]);
        $url = "/clientes/{$this->cliente->id}/documentos";

        $this->actingAs($this->operador)->post($url, ['archivos' => [UploadedFile::fake()->image('a.jpg')], 'tipo' => 'inventado'])->assertSessionHasErrors('tipo');
        $this->actingAs($this->operador)->post($url, ['archivos' => [UploadedFile::fake()->create('grande.pdf', 11000, 'application/pdf')], 'tipo' => 'otro'])->assertSessionHasErrors('archivos.0');
        $this->actingAs($this->operador)->post($url, ['archivos' => [UploadedFile::fake()->create('virus.exe', 10)], 'tipo' => 'otro'])->assertSessionHasErrors('archivos.0');
        $this->actingAs($this->operador)->post($url, ['archivos' => [UploadedFile::fake()->image('a.jpg')], 'tipo' => 'otro', 'movimiento_cuenta_id' => $ajeno->id])->assertStatus(422);

        $integracion = User::factory()->create();
        $integracion->forceFill(['es_integracion' => true])->save();
        $this->actingAs($integracion)->post($url, ['archivos' => [UploadedFile::fake()->image('a.jpg')], 'tipo' => 'otro'])->assertForbidden();

        $this->assertSame(0, Documento::count());
    }

    public function test_solo_admin_quita_un_documento_y_es_soft_delete_con_bitacora(): void
    {
        $this->actingAs($this->operador)->post("/clientes/{$this->cliente->id}/documentos", [
            'archivos' => [UploadedFile::fake()->image('cedula.jpg')], 'tipo' => 'cedula_rif',
        ])->assertSessionHasNoErrors();
        $doc = Documento::firstOrFail();
        $mediaId = $doc->getFirstMedia('archivo')->id;

        $this->actingAs($this->operador)->delete("/documentos/{$doc->id}")->assertForbidden();
        $this->assertNotSoftDeleted($doc);

        $this->actingAs($this->admin)->delete("/documentos/{$doc->id}")->assertRedirect();
        $this->assertSoftDeleted($doc);
        $this->assertSame($this->admin->id, Documento::withTrashed()->find($doc->id)->eliminado_por);
        $this->assertDatabaseHas('media', ['id' => $mediaId]); // el archivo no se borra
        $this->assertSame(1, Activity::where('description', 'documento_eliminado')->where('causer_id', $this->admin->id)->count());

        $this->actingAs($this->admin)->get("/clientes/{$this->cliente->id}")->assertInertia(fn ($p) => $p->has('documentos', 0));
    }

    // --- 3. Seriales desde foto o PDF ------------------------------------------------------------------------

    public function test_seriales_de_una_foto_descarta_ean_y_marca_el_vigente(): void
    {
        $vieja = $this->cargo(1, 'GARMIN VIEJO');
        SerialProducto::create(['movimiento_cuenta_id' => $vieja->id, 'cliente_id' => $this->cliente->id, 'serial' => '3SY12345F']);

        // 6 seriales (uno repetido y uno en minusculas), un EAN-13 y un numero de parte mezclados
        $this->fakeModelo('{"seriales":["3SY12345A","3sy12345b","S/N 3SY12345C","3SY12345D","3SY12345E","3SY12345F","3SY12345A","0753759312345","010-02810-00"]}');

        $r = $this->actingAs($this->operador)->post('/seriales/leer', ['archivo' => UploadedFile::fake()->image('caja.jpg', 1200, 900)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('disponible', true)->json();

        $this->assertSame(['3SY12345A', '3SY12345B', '3SY12345C', '3SY12345D', '3SY12345E', '3SY12345F'], array_column($r['seriales'], 'serial'));
        $this->assertContains('0753759312345', $r['descartados']);
        $this->assertNull($r['seriales'][0]['vigente']);
        $this->assertStringContainsString('GARMIN VIEJO', $r['seriales'][5]['vigente']);

        // aplicar: 5 unidades reciben los 5 libres; el vigente no se guarda (y si se intenta, el servidor lo rechaza)
        $compra = $this->cargo(5);
        $this->actingAs($this->operador)->post("/movimientos/{$compra->id}/seriales", [
            'seriales' => ['3SY12345A', '3SY12345B', '3SY12345C', '3SY12345D', '3SY12345F'],
        ])->assertSessionHasErrors('seriales.4');
        $this->assertSame(0, $compra->seriales()->count());

        $this->actingAs($this->operador)->post("/movimientos/{$compra->id}/seriales", [
            'seriales' => array_slice(array_column($r['seriales'], 'serial'), 0, 5),
            'archivo_seriales' => UploadedFile::fake()->image('caja.jpg'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(['3SY12345A', '3SY12345B', '3SY12345C', '3SY12345D', '3SY12345E'], $compra->seriales()->orderBy('id')->pluck('serial')->all());
        $doc = Documento::firstOrFail();
        $this->assertSame(['lista_seriales', $compra->id], [$doc->tipo, $doc->movimiento_cuenta_id]);
    }

    public function test_seriales_de_un_pdf_con_texto_sin_ia(): void
    {
        $this->requierePoppler('pdftotext');
        Http::fake();

        $this->actingAs($this->operador)->post('/seriales/leer', ['archivo' => $this->pdfTexto([
            'Factura 2026-1219 Garmin Forerunner 265 010-02810-00', 'S/N: 3SY12345A  3SY12345B', 'UPC 753759312345', 'Total 1,299.00',
        ], 'factura.pdf')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('fuente', 'texto_pdf')
            ->assertJsonPath('seriales.0.serial', '3SY12345A')
            ->assertJsonPath('seriales.1.serial', '3SY12345B')
            ->assertJsonCount(2, 'seriales');

        Http::assertNothingSent();
    }

    public function test_filtro_de_seriales(): void
    {
        $r = LectorSeriales::filtrar(['FORERUNNER', 'FR265', '3SY12345A', '0753759312345', '753759312345', '1234567890', ' 3sy12345a ', 'ABCDEFGHIJKLMN1'], true);

        $this->assertSame(['3SY12345A', '1234567890'], $r['seriales']);
        $this->assertContains('0753759312345', $r['descartados']);
        $this->assertContains('753759312345', $r['descartados']);
    }

    public function test_sin_ia_no_hay_lectura_de_seriales_ni_botones(): void
    {
        config(['ia.ocr_comprobantes' => false]);
        Http::fake();

        $this->actingAs($this->operador)->post('/seriales/leer', ['archivo' => UploadedFile::fake()->image('caja.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('disponible', false);
        $this->actingAs($this->operador)->get("/clientes/{$this->cliente->id}")->assertInertia(fn ($p) => $p->where('lectorIa', false));
        Http::assertNothingSent();
    }

    public function test_nueva_compra_guarda_el_archivo_de_seriales_en_la_linea_con_serial(): void
    {
        $this->actingAs($this->operador)->post('/movimientos', [
            'tipo' => 'cargo', 'cliente_id' => $this->cliente->id, 'fecha' => '2026-12-19', 'es_contado' => true,
            'modalidad_precio' => 'divisa', 'metodo_pago_inicial' => 'efectivo',
            'productos' => [
                ['descripcion' => 'Casco', 'cantidad' => 1, 'precio_unitario' => 50],
                ['descripcion' => 'GARMIN FORERUNNER 265', 'cantidad' => 2, 'precio_unitario' => 400, 'lleva_serial' => true, 'seriales' => ['3SY12345A', '3SY12345B']],
            ],
            'archivo_seriales' => UploadedFile::fake()->image('caja.jpg'),
        ])->assertSessionHasNoErrors();

        $linea = MovimientoCuenta::where('descripcion', 'GARMIN FORERUNNER 265')->firstOrFail();
        $doc = Documento::firstOrFail();
        $this->assertSame([$linea->id, 'lista_seriales'], [$doc->movimiento_cuenta_id, $doc->tipo]);
        $this->assertSame(2, $linea->seriales()->count());
    }
}
