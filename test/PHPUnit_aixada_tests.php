<?php
if (version_compare(PHP_VERSION, '8.0.0') < 0) {
    // En la consola (CLI) de PHP 7.4 suele tener un buffer de 0 esto proboca
    // que cuando aixada lanza `session_start();` PHPUnit 9 de el error:
    // - Cannot start session when headers already sent.
    // -> Arancamos la sesión antes que lo haga Aixada si estamos con PHP 7.4
    session_start();
}

// - Simulamos un GET para el test de envio de correos ja que Aixada usa alguno
//   de esos datos para indicar a los destinaterios desde que pagina se ha
//   enviado el mensaje.
$_SERVER = [
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'SERVER_NAME' => 'localhost',
    'SERVER_PORT' => '80',
    'REQUEST_URI' => '/index.php',
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME' => '/index.php',
    'PHP_SELF'    => '/index.php',
    'HTTP_HOST'   => 'localhost:80',
    'HTTP_SEC_FETCH_DEST' => 'document',
    'HTTP_SEC_FETCH_MODE' => 'navigate',
    'HTTP_SEC_FETCH_SITE' => 'none',
];

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\Depends;

/**
 * =============================================================================
 * El juego de pruebas está preparado para que funcione con:
 *      - PHP 7.4 con PHPUnit 9.6.35
 * y con:
 *      - PHP 8.5 con PHPUnit 13.2.6
 * =============================================================================
 */      

#[TestDox('Comprobar algunas partes del código de Aixada con PHPUnit')]
class PHPUnit_aixada_tests extends TestCase
{
    //———————————————————————————— Hojas de cálculo ————————————————————————————

    #[Test]
    #[TestDox('Comprobar importación de hojas de cálculo con PHP >= 7.4 ./external/php74/spreadsheet-reader')]
    public function test_comprobar_importacion_de_hojas_de_calculo(): void
    {  
        $base_folder = dirname(dirname(__FILE__)) . '/';
        require_once $base_folder . 'external/php74/spreadsheet-reader/SpreadsheetReader.php';
        require_once $base_folder . 'external/php74/spreadsheet-reader/php-excel-reader/excel_reader2.php';
        
        $i_sheet_import = function ($file_name) {
            $file_path = 'test/test-spreadsheet-files/' . $file_name;
            try {
                
                $Spreadsheet = new SpreadsheetReader($file_path);

                $Sheets = $Spreadsheet -> Sheets();
                $v_shets = [];
                foreach ($Sheets as $Index => $Name) {
                    $v_shet = [];
                    $Spreadsheet -> ChangeSheet($Index);
                    foreach ($Spreadsheet as $Key => $Row) {
                        $v_row = [];
                        foreach($Row as $k => $v) {
                            if ($v !== '') {
                                $v_row[$k]=$v;
                            }
                        }
                        if (count($v_row) > 0) {
                            $v_shet[$Key]=$v_row;
                        }
                    }
                    if (count($v_shet) > 0) {
                        $v_shets[$Name]=$v_shet;
                    }
                }
                return $v_shets;
            } catch (Exception $e) {
                error_log($e->getMessage());
                return [ $e->getMessage() ];
            }
        };

        $from_excel = [ 'Hoja1' => [
                1 => [ 0 => '1 to 9', 1 => 123456789.0, ],
                2 => [ 0 => 'Currency (Euro)', 1 => '5.43 €', ],
                3 => [ 0 => 'Currency (UK pound) +0,111', 1 => '£5.54', ],
                4 => [ 0 => 'Currency (US dollar) +0,111', 1 => '$5.65', ],
                5 => [ 0 => 'Normal (2 decimal) +0,111', 1 => '5.77', ],
                6 => [ 2 => 'C6', ],
                7 => [ 0 => 'àèìòù', 1 => 'ÀÈÌÒÙ', ],
                8 => [ 0 => 'áéíóú', 1 => 'ÁÉÍÓÚ', ],
                9 => [ 0 => 'aeiou', 1 => 'AEIOU', ],
                10 => [ 0 => 'çñäïü', 1 => 'ÇÑÄÏÜ', ],
                12 => [ 0 => 'Christmas 2026', 1 => '12/25/2026', ],
                13 => [ 0 => 'Last day of the past year', 1 => '12/31/2025', ],
                14 => [ 0 => 'Saint Stephen\'s Day', 1 => '12/26/2026', ],
                16 => [ 4 => 'E16', ] ],
             'Hoja2' => [ 2 => [ 1 => 'B2', ] ] ];
        $from_ods = [ 'Hoja1' => [
                0 => [ 0 => '1 to 9', 1 => '123456789', ],
                1 => [ 0 => 'Currency (Euro)', 1 => '5,43 €', ],
                2 => [ 0 => 'Currency (UK pound) +0,111', 1 => '£5,54', ],
                3 => [ 0 => 'Currency (US dollar) +0,111', 1 => '$5,65', ],
                4 => [ 0 => 'Normal (2 decimal) +0,111', 1 => '5,77', ],
                5 => [ 2 => 'C6', ],
                6 => [ 0 => 'àèìòù', 1 => 'ÀÈÌÒÙ', ],
                7 => [ 0 => 'áéíóú', 1 => 'ÁÉÍÓÚ', ],
                8 => [ 0 => 'aeiou', 1 => 'AEIOU', ],
                9 => [ 0 => 'çñäïü', 1 => 'ÇÑÄÏÜ', ],
                11 => [ 0 => 'Christmas 2026', 1 => '25/12/2026', ],
                12 => [ 0 => 'Last day of the past year', 1 => '31/12/2025', ],
                13 => [ 0 => 'Saint Stephen\'s Day', 1 => '26/12/2026', ],
                15 => [ 4 => 'E16', ] ],
             'Hoja2' => [ 1 => [ 1 => 'B2' ] ] ];
        $from_csv_sheet = [
            0 => [ 0 => '1 to 9', 1 => '123456789', ],
            1 => [ 0 => 'Currency (Euro)', 1 => '5,43 €', ],
            2 => [ 0 => 'Currency (UK pound) +0,111', 1 => '£5,54', ],
            3 => [ 0 => 'Currency (US dollar) +0,111', 1 => '$5,65', ],
            4 => [ 0 => 'Normal (2 decimal) +0,111', 1 => '5,77', ],
            5 => [ 2 => 'C6', ],
            6 => [ 0 => 'àèìòù', 1 => 'ÀÈÌÒÙ', ],
            7 => [ 0 => 'áéíóú', 1 => 'ÁÉÍÓÚ', ],
            8 => [ 0 => 'aeiou', 1 => 'AEIOU', ],
            9 => [ 0 => 'çñäïü', 1 => 'ÇÑÄÏÜ', ],
            11 => [ 0 => 'Christmas 2026', 1 => '12/25/2026', ],
            12 => [ 0 => 'Last day of the past year', 1 => '12/31/2025', ],
            13 => [ 0 => 'Saint Stephen\'s Day', 1 => '12/26/2026', ],
            15 => [ 4 => 'E16', ], ];

        // Provamos los distintos archivos
        $this->assertEquals(['sheet.csv' => $from_csv_sheet ], $i_sheet_import('sheet.csv'));

        $this->assertEquals(['sheet.tsv' => $from_csv_sheet ], $i_sheet_import('sheet.tsv'));

        $this->assertEquals($from_ods, $i_sheet_import('sheet.ods'));

        $this->assertEquals($from_excel, $i_sheet_import('sheet.xls'));

        $this->assertEquals($from_excel, $i_sheet_import('sheet.xlsx'));

    }

    //——————————————————————————————— Correo ———————————————————————————————————
    // - Como servidor de SMTP local de pruevas se debe ejecutar
    //      [mailpit](https://mailpit.axllent.org/) desde linia de mandatos del
    //      sistema.
    // - Para acceder al SMTP:  http://localhost:1025
    // - Para ver correos:      http://localhost:8025

    #[Test]
    #[TestDox('Comprobar el envio de correos')]
    public function test_enviar_un_email(): string
    {
        $date = new DateTime();
        $email_sent_on = "=>" . $date->format('Y-m-d H:i:s.u') . "<= ";
        
        $this->define_root();
        require_once __ROOT__ . "php/utilities/general.php";
        $this->put_config([
            'admin_email' => "test@dummy_origin.com",
            'email_SMTP_pswd' => 'no_nesesario',
            'email_safe_replyTo' => true,
            'email_SMTP_host' => 'localhost',
            'email_SMTP_port' => 1025,
            'email_SMTP_encryption' => '',
            'email_SMTP_verifyCert' => false
        ]);
        
        $toEmail = 'some-user@dummy_destination.com'; 
        $options = [
            'cc' => 'another-user@dummy_destination.com,yet-another-user@dummy_destination.com',
            'bcc' => 'and-another-user@dummy_destination.com'
        ];

        $testUTF = 'áàéèïíoóòüúçñ ÁÀÉÈÏÍOÓÒÜÚÇÑ €=EUR';

        $subject = $email_sent_on . "IT'S A TEST: ". $testUTF;

        $messageHTML = "<b>Is a test using PHP v." . PHP_VERSION . "</b><br>
            Test utf-8: " . $testUTF . "<br><br>
            Options:<br><pre style='margin: 0 0 0 3em'>" . 
                'toEmail => ' . $toEmail ."\n" .
                var_export($options, true). 
            "</pre>
            Config:<br><pre style='margin: 0 0 0 3em'>" . var_export(array(
                'coop_name' => get_config('coop_name'),
                'admin_email' => get_config('admin_email'),
                'email_SMTP_host' => get_config('email_SMTP_host'),
                'email_SMTP_pswd' => '(hidden)',
                'email_SMTP_port' => get_config('email_SMTP_port'),
                'email_SMTP_encryption' => get_config('email_SMTP_encryption'),
                'email_SMTP_verifyCert' => get_config('email_SMTP_verifyCert')
                ), true) . "</pre>";

        $email_was_sent = send_mail($toEmail, $subject, $messageHTML, $options);
        ob_end_flush();
        $this->assertEquals(true, $email_was_sent);

        return $email_sent_on;
    }

    #[Test]
    #[TestDox('Comprobar la recepción de un correo')]
    /**
     * @depends test_enviar_un_email
     */
    #[Depends('test_enviar_un_email')]
    public function test_recepcion_del_email(string $email_sent_on): void
    {
        $json = @file_get_contents('http://localhost:8025/api/v1/messages');

        if ($json === false) {
            throw new RuntimeException('No se puede conectar com Mailpit.');
        }
        $data = json_decode($json, true);

        $found = false;
        foreach ($data['messages'] as $k => $m) {
            // Se usa str_contains() ya que Aixada pone un prefijo con nombre coop
            if ( str_contains($m['Subject'],$email_sent_on) ) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Se ha recivido correctamente el correo.');
    }

    //————————————————————————————————— Aixada —————————————————————————————————

    #[Test]
    #[TestDox('Comprobar función DBWrap->get_error() de ./php/inc/database.php')]
    public function test_comprobar_funcion_get_error_de_DBWrap(): void
    {
        // Instanciamos la db de Aixada
        $db_aixada = $this->get_db();

        // Ejecutar en vacio
        $errorMsg = $db_aixada->get_error();
        $this->assertEmpty($errorMsg);

        // Ejecitar una SELECT, no responde error.
        $rs = $db_aixada->Execute('SELECT id FROM aixada_user where id=1;');
        $errorMsg = $db_aixada->get_error();
        $this->assertEmpty($errorMsg);

        $error_occurred = false;
        try {
            $rs = $db_aixada->Execute('SELECT id FROM aixada_userr where id=1;');
        } catch (Exception $e) {
            $error_occurred = true;
            $errorMsg = $db_aixada->get_error();
            // error_log('$errorMsg ="' . $errorMsg . '"');
            $this->assertNotEmpty($errorMsg);
            $this->assertEquals("Table 'lacistella2.aixada_userr' doesn't exist", $errorMsg);
        }
        $this->assertEquals(true, $error_occurred);
    }

    #[Test]
    #[TestDox('Comprobar valor DBWrap->current_query_SQL de ./php/inc/database.php vía ./php/lib/table_with_ref.php')]
    public function test_comprobar_valor_de_current_query_SQL_en_DBWrap(): void
    {
        // Instanciamos la db de Aixada
        $db_aixada = $this->get_db();

        require_once __ROOT__ . 'php/lib/table_with_ref.php';

        $fkm = new foreign_key_manager("aixada_version");
        $this->assertEquals('SELECT * FROM aixada_version LIMIT 1', $db_aixada->current_query_SQL);

        $error_occurred = false;
        try {
            $fkm = new foreign_key_manager("aixada_userr");
        } catch (Exception $e) {
            $error_occurred = true;
            // error_log('$db_aixada->current_query_SQL ="' . $db_aixada->current_query_SQL . '"');
            $this->assertEquals('SHOW CREATE TABLE aixada_userr', $db_aixada->current_query_SQL);
        }
        $this->assertEquals(true, $error_occurred);
    }

    //————————————————————————— Dolibarr bridge: orders ——————————————————————————

    #[Test]
    #[TestDox('Dolibarr orders: payloads, rounding and expected totals')]
    public function test_dolibarr_orders_build_documents(): void
    {
        $this->require_dolibarr_bridge();
        $S = '\Aixada\Bridge\Dolibarr\OrdersSync';

        $docs = $S::buildDocuments($this->dolibarr_order(), $this->dolibarr_rows());

        // Supplier order: one line per product and UF, never rev tax.
        $supplier = $docs['supplier'];
        $this->assertSame('aixada-order-7', $supplier['payload']['ref_ext']);
        $this->assertSame(
            array('Pa [PA-1] - UF 1', 'Pa [PA-1] - UF 2', 'Oli - UF 2'),
            array_column($supplier['payload']['lines'], 'desc')
        );
        $this->assertSame(array(0, 0, 0), array_column($supplier['payload']['lines'], 'product_type'));
        $this->assertSame(array('0', '0', '0'), array_column($supplier['payload']['lines'], 'localtax1_tx'));
        $this->assertSame('1.5000', $supplier['payload']['lines'][0]['qty']);
        $this->assertSame('1.23', $supplier['payload']['lines'][0]['subprice']);
        $this->assertSame('4.00', $supplier['payload']['lines'][0]['tva_tx']);
        // 1.85 + 2.46 + 2.10 ; VAT 0.07 + 0.10 + 0.44
        $this->assertSame(array('ht' => 641, 'tva' => 61, 'localtax1' => 0), $supplier['expected']);

        // UF 1: Pa 1.5 x 1.23 = 1.845 -> 1.85 (VAT 4% 0.07) + rev 5% of 1.85 = 0.09 (VAT 0.00)
        $uf1 = $docs['ufs'][1];
        $this->assertSame('aixada-order-7-uf-1', $uf1['payload']['ref_ext']);
        $this->assertCount(2, $uf1['payload']['lines']);
        $rev = $uf1['payload']['lines'][1];
        $this->assertSame('Impost revolucionari 5.00 % (IVA 4.00 %)', $rev['desc']);
        $this->assertSame(array(1, '1.0000', '0.09', '4.00', '0'),
            array($rev['product_type'], $rev['qty'], $rev['subprice'], $rev['tva_tx'], $rev['localtax1_tx']));
        $this->assertArrayNotHasKey('fk_product', $rev);
        $this->assertSame(array('ht' => 194, 'tva' => 7, 'localtax1' => 0), $uf1['expected']);

        // UF 2: one rev line per VAT rate. Pa 2.46 -> rev 0.12 (4%), Oli 2.10 -> rev 0.11 (21%, VAT 0.02)
        $uf2 = $docs['ufs'][2];
        $this->assertSame(
            array('Pa [PA-1]', 'Oli', 'Impost revolucionari 5.00 % (IVA 4.00 %)', 'Impost revolucionari 5.00 % (IVA 21.00 %)'),
            array_column($uf2['payload']['lines'], 'desc')
        );
        $this->assertSame(array('0.12', '0.11'), array_column(array_slice($uf2['payload']['lines'], 2), 'subprice'));
        $this->assertSame(array('ht' => 479, 'tva' => 56, 'localtax1' => 0), $uf2['expected']);

        // Rev tax product configured: used on rev lines only.
        $docs = $S::buildDocuments($this->dolibarr_order(), $this->dolibarr_rows(), array('rev_tax_product_id' => '42'));
        $this->assertSame(42, $docs['ufs'][2]['payload']['lines'][3]['fk_product']);
        $this->assertArrayNotHasKey('fk_product', $docs['ufs'][2]['payload']['lines'][0]);
        $this->assertFalse($S::hasFreeTextRevTax($docs, array('rev_tax_product_id' => 42)));

        $this->expectException(\RuntimeException::class);
        $S::buildDocuments($this->dolibarr_order(), $this->dolibarr_rows(), array('rev_tax_product_id' => 'abc'));
    }

    #[Test]
    #[TestDox('Dolibarr orders: product names are trimmed')]
    public function test_dolibarr_orders_trim_names(): void
    {
        $this->require_dolibarr_bridge();
        $row = array('product_id' => '30', 'product_name' => " Cava  Brut\tNature Reserva ",
            'custom_product_ref' => ' CV-1 ', 'iva_percent' => '21.00', 'rev_tax_percent' => '0.00',
            'unit_price' => '10.00', 'qty' => '1.0000', 'uf_id' => '3');
        $docs = \Aixada\Bridge\Dolibarr\OrdersSync::buildDocuments($this->dolibarr_order(), array($row));
        $this->assertSame('Cava Brut Nature Reserva [CV-1]', $docs['ufs'][3]['payload']['lines'][0]['desc']);
        $this->assertSame('Cava Brut Nature Reserva [CV-1] - UF 3', $docs['supplier']['payload']['lines'][0]['desc']);
    }

    #[Test]
    #[TestDox('Dolibarr bridge: deferred tasks run once, isolated, output discarded')]
    public function test_dolibarr_after_response(): void
    {
        $this->require_dolibarr_bridge();
        require_once __ROOT__ . 'php/bridges/dolibarr/AfterResponse.php';
        $A = '\Aixada\Bridge\Dolibarr\AfterResponse';
        $ran = array();
        $A::add(function () use (&$ran) { $ran[] = 1; echo 'noise'; });
        $A::add(function () { throw new \RuntimeException('boom'); });
        $A::add(function () use (&$ran) { $ran[] = 3; });

        ob_start();
        $A::run();
        $A::run(); // second call: nothing left to run
        $printed = ob_get_clean();

        $this->assertSame(array(1, 3), $ran);
        $this->assertSame('', $printed);
    }

    #[Test]
    #[TestDox('Dolibarr orders: purchase order cancels out the UF orders to the cent')]
    public function test_dolibarr_orders_exact_cancellation(): void
    {
        $this->require_dolibarr_bridge();
        // 0.33 x 1.5 = 0.495 -> 0.50 per UF; one aggregated line would give 0.99, not 1.00.
        $row = array('product_id' => '20', 'product_name' => 'Ou', 'custom_product_ref' => null,
            'iva_percent' => '10.00', 'rev_tax_percent' => '3.00', 'unit_price' => '0.33', 'qty' => '1.5000');
        $docs = \Aixada\Bridge\Dolibarr\OrdersSync::buildDocuments(
            $this->dolibarr_order(), array($row + array('uf_id' => '1'), $row + array('uf_id' => '2'))
        );

        $this->assertSame(100, $docs['supplier']['expected']['ht']);
        $products = 0;
        foreach ($docs['ufs'] as $doc) {
            foreach ($doc['payload']['lines'] as $line) {
                if ($line['product_type'] === 0) {
                    $products += \Aixada\Bridge\Dolibarr\Money::mulRound(
                        \Aixada\Bridge\Dolibarr\Money::toCents($line['subprice']),
                        \Aixada\Bridge\Dolibarr\Money::toUnits4($line['qty']), 10000);
                }
            }
        }
        $this->assertSame($docs['supplier']['expected']['ht'], $products);
    }

    #[Test]
    #[TestDox('Dolibarr orders: sync is idempotent and resumes after a failure')]
    public function test_dolibarr_orders_sync_idempotent(): void
    {
        $this->require_dolibarr_bridge();
        $store = $this->dolibarr_fake_store();
        $client = $this->dolibarr_fake_client();
        $sync = new \Aixada\Bridge\Dolibarr\OrdersSync($client, $store);

        // UF 2 has no thirdparty yet: the rest is created, the job fails.
        unset($store->map['uf|2']);
        try {
            $sync->syncOrder(7);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('UF 2 has no Dolibarr thirdparty', $e->getMessage());
        }
        $this->assertSame(1, $client->created['supplierorders']);
        $this->assertSame(1, $client->created['orders']);

        // Map UF 2 and retry: only the missing order is created.
        $store->map['uf|2'] = 502;
        $sync->syncOrder(7);
        $sync->syncOrder(7);
        $this->assertSame(1, $client->created['supplierorders']);
        $this->assertSame(2, $client->created['orders']);

        // Supplier order: ref_ext set by update after create, date = order date.
        $supplier = $client->docs['supplierorders'][$store->map['supplierorder|7']];
        $this->assertSame('aixada-order-7', $supplier['ref_ext']);
        $this->assertSame(strtotime('2026-12-10 12:00:00'), $supplier['date']);
        $this->assertSame(
            array(array('supplierorders', $store->map['supplierorder|7'], array('ref_ext' => 'aixada-order-7'))),
            $client->updated
        );

        // The supplier order mapping is lost: found again by ref_ext, not recreated.
        unset($store->map['supplierorder|7']);
        $sync->syncOrder(7);
        $this->assertSame(1, $client->created['supplierorders']);

        // The mapping is lost but the document exists: found by ref_ext.
        unset($store->map['order|7-2']);
        $sync->syncOrder(7);
        $this->assertSame(2, $client->created['orders']);
        $this->assertArrayHasKey('order|7-2', $store->map);
    }

    #[Test]
    #[TestDox('Dolibarr orders: totals that differ from Aixada fail the job')]
    public function test_dolibarr_orders_totals_mismatch(): void
    {
        $this->require_dolibarr_bridge();
        $store = $this->dolibarr_fake_store();
        $client = $this->dolibarr_fake_client();
        $client->recargo = true; // recargo de equivalencia enabled in Dolibarr
        $sync = new \Aixada\Bridge\Dolibarr\OrdersSync($client, $store);

        $sync->runJob(array('id' => 1, 'oper' => 'sync', 'aixada_id' => 7));
        $this->assertSame('failed', $store->jobs[1][0]);
        $this->assertStringContainsString('localtax1 expected 0.00', $store->jobs[1][1]);
        // Documents are mapped anyway, so a retry never creates them twice.
        $this->assertArrayHasKey('supplierorder|7', $store->map);
        $this->assertArrayHasKey('order|7-1', $store->map);
    }

    #[Test]
    #[TestDox('Dolibarr orders: reopen deletes drafts only')]
    public function test_dolibarr_orders_remove(): void
    {
        $this->require_dolibarr_bridge();
        $store = $this->dolibarr_fake_store();
        $client = $this->dolibarr_fake_client();
        $sync = new \Aixada\Bridge\Dolibarr\OrdersSync($client, $store);
        $sync->syncOrder(7);

        // The UF 1 order was validated in Dolibarr meanwhile.
        $client->docs['orders'][$store->map['order|7-1']]['status'] = 1;

        try {
            $sync->removeOrder(7);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer a draft', $e->getMessage());
        }
        $this->assertArrayNotHasKey('supplierorder|7', $store->map);
        $this->assertArrayNotHasKey('order|7-2', $store->map);
        $this->assertArrayHasKey('order|7-1', $store->map);
    }

    #[Test]
    #[TestDox('Dolibarr orders: error messages never contain the URL')]
    public function test_dolibarr_orders_describe_error(): void
    {
        $this->require_dolibarr_bridge();
        $e = new \Aixada\Http\Exception(
            'cURL error 6: Could not resolve host: erp.example.org', 0, null, 'https://erp.example.org/api'
        );
        $msg = \Aixada\Bridge\Dolibarr\OrdersSync::describeError($e);
        $this->assertSame('Dolibarr unreachable (cURL error 6)', $msg);

        $e = new \Exception('{"error":{"code":400,"message":"Bad Request: socid"}}', 400);
        $this->assertSame('HTTP 400: Bad Request: socid',
            \Aixada\Bridge\Dolibarr\OrdersSync::describeError($e));
    }

    //——————————————————————— Dolibarr bridge: third parties ———————————————————————

    #[Test]
    #[TestDox('Dolibarr thirdparties: an import syncs only new and changed providers')]
    public function test_dolibarr_thirdparties_import_diff(): void
    {
        $this->require_dolibarr_bridge();
        $T = '\Aixada\Bridge\Dolibarr\ThirdpartiesSync';
        $before = $this->dolibarr_providers();
        $after = $before;

        $after[12]['address'] = '  ' . $after[12]['address'] . ' '; // whitespace only: not a change
        $after[22]['phone1'] = '930000000';                         // changed
        $after[25]['active'] = 0;                                    // deactivated
        $after[2]['phone2'] = '930000001';                           // phone2 is not synced
        $after[99] = array('id' => 99, 'name' => 'New provider', 'nif' => '', 'address' => '', 'zip' => '',
            'city' => '', 'phone1' => '', 'phone2' => '', 'email' => '', 'web' => '', 'active' => 1);

        $this->assertSame(array(22, 25, 99), $T::changedProviders($T::snapshot($before), $T::snapshot($after)));
        $this->assertSame(array(), $T::changedProviders($T::snapshot($before), $T::snapshot($before)));
    }

    #[Test]
    #[TestDox('Dolibarr thirdparties: provider fields for create and update')]
    public function test_dolibarr_thirdparties_fields(): void
    {
        $this->require_dolibarr_bridge();
        $T = '\Aixada\Bridge\Dolibarr\ThirdpartiesSync';
        $p = $this->dolibarr_providers()[12];

        $create = $T::fields($p, true);
        $this->assertSame('Loxarel', $create['name']);
        $this->assertSame('aixada-provider-12', $create['ref_ext']);
        $this->assertSame(array(1, 1, 0, -1, 4), array($create['fournisseur'], $create['status'],
            $create['client'], $create['code_fournisseur'], $create['country_id']));
        $this->assertSame('Masia Can Mayol, s/n', $create['address']); // trimmed
        $this->assertSame('', $create['url']);

        // Update: empty Aixada values are not sent (don't wipe Dolibarr data).
        $update = $T::fields($p, false);
        $this->assertArrayNotHasKey('url', $update);
        $this->assertArrayNotHasKey('code_fournisseur', $update);
        $this->assertArrayNotHasKey('client', $update);

        $p['active'] = '0';
        $this->assertSame(0, $T::fields($p, false)['status']);
        $this->assertSame('B59915249', $T::normalizeNif(' b-59.915 249 '));
        $this->assertSame('can calopa', $T::normalizeName('  Can  Calopà '));
    }

    #[Test]
    #[TestDox('Dolibarr thirdparties: matching never creates duplicates')]
    public function test_dolibarr_thirdparties_decide(): void
    {
        foreach (array(false, true) as $preload) {
            [$sync, $store, $client] = $this->dolibarr_thirdparties_setup();
            if ($preload) {
                $sync->preloadThirdparties();
            }
            $d = fn($id, $same = false) => $sync->decide($store->providers[$id], $same);

            $this->assertSame(array('update', 5), array_slice(array_values($d(4)), 0, 2), 'mapped');
            $this->assertSame(array('link', 21), array_slice(array_values($d(30)), 0, 2), 'ref_ext');
            $this->assertSame(array('link', 6), array_slice(array_values($d(22)), 0, 2), 'unique NIF');
            $this->assertSame('blocked', $d(10)['action'], 'NIF shared by two Aixada providers');
            $this->assertStringContainsString('NIF G65721490', $d(10)['reason']);
            $this->assertSame('blocked', $d(2)['action'], 'same name, no NIF');
            $this->assertStringContainsString('same name', $d(2)['reason']);
            $this->assertSame('create', $d(2, true)['action'], 'same name allowed by a person');
            $this->assertSame('create', $d(12)['action'], 'no match');
            if ($preload) {
                $this->assertSame(1, $client->listCalls, 'preloaded: one list call only');
            }
        }
    }

    #[Test]
    #[TestDox('Dolibarr thirdparties: create once, then update; delete closes')]
    public function test_dolibarr_thirdparties_sync(): void
    {
        [$sync, $store, $client] = $this->dolibarr_thirdparties_setup();

        $id = $sync->syncProvider(12);
        $this->assertSame(1, $client->created['thirdparties']);
        $this->assertSame($id, $store->map['provider|12']);
        $this->assertSame('aixada-provider-12', $client->docs['thirdparties'][$id]['ref_ext']);

        // Edit in Aixada: update, never a second create.
        $store->providers[12]['phone1'] = '938 000 000';
        $this->assertSame($id, $sync->syncProvider(12));
        $this->assertSame(1, $client->created['thirdparties']);
        $this->assertSame('938 000 000', $client->docs['thirdparties'][$id]['phone']);

        // Mapping lost: found again by ref_ext.
        unset($store->map['provider|12']);
        $this->assertSame($id, $sync->syncProvider(12));
        $this->assertSame(1, $client->created['thirdparties']);

        // Deactivated, then deleted in Aixada: closed, mapping kept.
        $store->providers[12]['active'] = '0';
        $sync->syncProvider(12);
        $this->assertSame(0, $client->docs['thirdparties'][$id]['status']);
        $client->docs['thirdparties'][$id]['status'] = 1;
        unset($store->providers[12]);
        $sync->runJob(array('id' => 9, 'oper' => 'close', 'aixada_id' => 12));
        $this->assertSame('done', $store->jobs[9][0]);
        $this->assertSame(0, $client->docs['thirdparties'][$id]['status']);
        $this->assertSame($id, $store->map['provider|12']);

        // Blocked provider: the job fails with the reason, nothing created.
        $sync->runJob(array('id' => 10, 'oper' => 'sync', 'aixada_id' => 10));
        $this->assertSame('failed', $store->jobs[10][0]);
        $this->assertSame(1, $client->created['thirdparties']);

        // Manual link refuses a third party linked to another provider.
        $this->expectException(\RuntimeException::class);
        $sync->link(10, 5);
    }

    //——————————————————————— Dolibarr bridge: UFs and members ———————————————————————

    #[Test]
    #[TestDox('Dolibarr members: third party and member fields, names and IBAN')]
    public function test_dolibarr_members_fields(): void
    {
        $this->require_dolibarr_bridge();
        $M = '\Aixada\Bridge\Dolibarr\MembersSync';
        $uf = $this->dolibarr_ufs()[5];

        $tp = $M::thirdpartyFields($uf, true);
        $this->assertSame(array('Joana Puig Vidal', 'cv05', 1, 0, 1, 'aixada-uf-5', -1, 4),
            array($tp['name'], $tp['name_alias'], $tp['client'], $tp['fournisseur'], $tp['status'], $tp['ref_ext'],
                $tp['code_client'], $tp['country_id']));
        $this->assertArrayNotHasKey('idprof1', $M::thirdpartyFields($uf, false)); // empty: not sent on update

        $new = $M::memberFields($uf, 77, 2, null);
        $this->assertSame(array(77, 'aixada-uf-5', 'Joana', 'Puig Vidal', 2, 'phy', '600000005'),
            array($new['socid'], $new['ref_ext'], $new['firstname'], $new['lastname'], $new['typeid'], $new['morphy'],
                $new['phone_mobile']));
        $this->assertArrayNotHasKey('statut', $new);

        // Same person, split differently in Dolibarr: the names are kept.
        $upd = $M::memberFields($uf, 77, 2, array('firstname' => 'Joana Puig', 'lastname' => 'Vidal'));
        $this->assertArrayNotHasKey('firstname', $upd);
        $this->assertArrayNotHasKey('typeid', $upd);
        $this->assertSame(array('', 'Admin'), $M::splitName('Admin'));

        $this->assertTrue($M::validIban($M::normalizeIban('es91 2100 0418 4502 0005 1332')));
        $this->assertFalse($M::validIban($M::normalizeIban('ES92 2100 0418 4502 0005 1332')));
        $this->assertFalse($M::validIban($M::normalizeIban('2100 0418 4502 0005 1332'))); // CCC, not an IBAN
    }

    #[Test]
    #[TestDox('Dolibarr members: existing UFs are linked, new ones created once; inactive ones closed')]
    public function test_dolibarr_members_sync(): void
    {
        [$sync, $store, $client] = $this->dolibarr_members_setup();

        // cv02 exists in Dolibarr (third party 2 by name_alias, member 7 by fk_soc, user 7).
        $ids = $sync->syncUf(2);
        $this->assertSame(array('thirdparty' => 2, 'member' => 7, 'user' => 7), $ids);
        $this->assertSame(0, $client->created['thirdparties'] + $client->created['members']);
        $this->assertSame('aixada-uf-2', $client->docs['thirdparties'][2]['ref_ext']);
        $this->assertSame('aixada-uf-2', $client->docs['members'][7]['ref_ext']);
        $this->assertSame('Henk', $client->docs['members'][7]['firstname']); // not re-split
        // The member PUT copies its phone to the third party; ours is written last.
        $this->assertSame('600000002', $client->docs['thirdparties'][2]['phone']);

        // cv05 is new: third party + validated member, once.
        $ids = $sync->syncUf(5);
        $this->assertSame(1, $client->created['thirdparties']);
        $this->assertSame(1, $client->created['members']);
        $m = $client->docs['members'][$ids['member']];
        $this->assertSame(array($ids['thirdparty'], 1, 2, 'aixada-uf-5'), array($m['socid'], $m['statut'], $m['typeid'], $m['ref_ext']));
        $this->assertNull($ids['user']);
        $this->assertSame(1, $client->created['bankaccounts']);
        $this->assertSame(1, $client->bankaccounts[$ids['thirdparty']][0]['default_rib']);
        $sync->syncUf(5);
        unset($store->map['uf|5'], $store->map['member|5']); // mapping lost: found again by ref_ext
        $this->assertSame($ids, $sync->syncUf(5));
        $this->assertSame(array(1, 1), array($client->created['thirdparties'], $client->created['members']));
        $this->assertSame(1, $client->created['bankaccounts']);

        // A user created by hand on the member card is linked by the next sync.
        $client->docs['members'][$ids['member']]['user_id'] = 40;
        $this->assertSame(40, $sync->syncUf(5)['user']);
        $this->assertSame(40, $store->map['user|5']);

        // New IBAN: our account is updated, not duplicated.
        $store->ufs[5]['bank_account'] = 'ES7921000813610123456789';
        $sync->syncUf(5);
        $this->assertCount(1, $client->bankaccounts[$ids['thirdparty']]);
        $this->assertSame('ES7921000813610123456789', $client->bankaccounts[$ids['thirdparty']][0]['iban']);

        // Deactivated: closed and resiliated, mappings kept; reactivated: reopened.
        $store->ufs[5]['active'] = '0';
        $sync->syncUf(5);
        $this->assertSame(0, $client->docs['thirdparties'][$ids['thirdparty']]['status']);
        $this->assertSame(0, $client->docs['members'][$ids['member']]['statut']);
        $this->assertSame($ids['thirdparty'], $store->map['uf|5']);
        $store->ufs[5]['active'] = '1';
        $sync->syncUf(5);
        $this->assertSame(1, $client->docs['thirdparties'][$ids['thirdparty']]['status']);
        $this->assertSame(1, $client->docs['members'][$ids['member']]['statut']);

        // Invalid IBAN: the job fails without the number in the error.
        $store->ufs[5]['bank_account'] = 'ES00 1111 2222 3333 4444 5555';
        $sync->runJob(array('id' => 3, 'oper' => 'sync', 'aixada_id' => 5));
        $this->assertSame('failed', $store->jobs[3][0]);
        $this->assertStringNotContainsString('1111', $store->jobs[3][1]);

        // Same name as a free third party, no alias: blocked; excluded UF: nothing.
        $sync->runJob(array('id' => 4, 'oper' => 'sync', 'aixada_id' => 6));
        $this->assertSame('failed', $store->jobs[4][0]);
        $this->assertSame(array('thirdparty' => null, 'member' => null, 'user' => null), $sync->syncUf(1));
        $this->assertSame(1, $client->created['thirdparties']); // cv05 only
    }

    #[Test]
    #[TestDox('Dolibarr members: a UserAndUf change syncs only the UFs it touched')]
    public function test_dolibarr_members_diff(): void
    {
        $this->require_dolibarr_bridge();
        $M = '\Aixada\Bridge\Dolibarr\MembersSync';
        $before = $this->dolibarr_ufs();
        $after = $before;
        $after[2]['member_name'] .= ' ';          // whitespace only
        $after[5]['email'] = 'new@example.org';   // updateMember
        $after[6]['member_id'] = null;            // removeMember: last member gone
        unset($after[1]);                         // (UFs are not deleted, but be safe)
        $after[9] = $before[5];                   // createUF / createUserMember
        $this->assertSame(array(1, 5, 6, 9), $M::changedUfs($M::snapshot($before), $M::snapshot($after)));
    }

    private function dolibarr_ufs(): array
    {
        $u = fn($id, $alias, $name, $member_id) => array('id' => (string) $id, 'name' => $alias, 'active' => '1',
            'member_id' => $member_id, 'member_name' => $name, 'nif' => '', 'address' => 'C/ Major, 1 ', 'zip' => '08198',
            'city' => 'Sant Cugat', 'phone1' => '60000000' . $id, 'phone2' => null, 'bank_name' => '', 'bank_account' => '',
            'email' => "uf{$id}@example.org");
        $ufs = array(
            1 => $u(1, 'Admin', 'admin', '1'),
            2 => $u(2, 'cv02', 'Henk Hobbelink', '3'),
            5 => $u(5, 'cv05', 'Joana Puig Vidal', '8'),
            6 => $u(6, 'cv06', 'La  Rural', '9'),
        );
        $ufs[5]['bank_account'] = 'ES91 2100 0418 4502 0005 1332';
        return $ufs;
    }

    private function dolibarr_members_setup(): array
    {
        $this->require_dolibarr_bridge();
        $client = $this->dolibarr_fake_client();
        $client->docs['thirdparties'] = array(
            2 => array('id' => 2, 'name' => 'Henk Hobbelink', 'name_alias' => 'cv02', 'client' => 1, 'ref_ext' => null, 'status' => 1),
            8 => array('id' => 8, 'name' => 'La Rural', 'name_alias' => '', 'client' => 0, 'ref_ext' => null, 'status' => 1),
        );
        $client->docs['members'] = array(
            7 => array('id' => 7, 'socid' => 2, 'user_id' => 7, 'statut' => 1, 'ref_ext' => null,
                'firstname' => 'Henk', 'lastname' => 'Hobbelink', 'phone' => '93 000 00 00'),
        );
        $store = new class($this->dolibarr_ufs()) extends \Aixada\Bridge\Dolibarr\Store {
            public array $map = array();
            public array $jobs = array();
            public function __construct(public array $ufs) {}
            public function getMap(string $entity, string $aixada_id): ?int { return $this->map["{$entity}|{$aixada_id}"] ?? null; }
            public function setMap(string $entity, string $aixada_id, int $dolibarr_id): void { $this->map["{$entity}|{$aixada_id}"] = $dolibarr_id; }
            public function getAixadaId(string $entity, int $dolibarr_id): ?string
            {
                foreach ($this->map as $k => $v) {
                    [$e, $a] = explode('|', $k, 2);
                    if ($e === $entity && $v === $dolibarr_id) { return $a; }
                }
                return null;
            }
            public function getUf(int $id): ?array { return $this->ufs[$id] ?? null; }
            public function getUfs(): array { return $this->ufs; }
            public function startJob(int $job_id): void {}
            public function finishJob(int $job_id, string $status, ?string $error = null): void { $this->jobs[$job_id] = array($status, $error); }
            public function lock(string $name): bool { return true; }
            public function unlock(string $name): void {}
        };
        $sync = new \Aixada\Bridge\Dolibarr\MembersSync($client, $store, array('type' => 2));
        return array($sync, $store, $client);
    }

    private function dolibarr_providers(): array
    {
        $p = fn($id, $name, $nif) => array('id' => (string) $id, 'name' => $name, 'nif' => $nif,
            'address' => 'Masia Can Mayol, s/n ', 'zip' => '08735 ', 'city' => 'Vilobí', 'phone1' => '',
            'phone2' => null, 'email' => 'info@example.org', 'web' => '', 'active' => '1');
        return array(
            2 => $p(2, 'La Rural', ''),
            4 => $p(4, 'BOLET BEN FET', ''),
            10 => $p(10, 'Can Galderic', 'G65721490'),
            12 => $p(12, 'Loxarel', 'B59915249'),
            22 => $p(22, 'Can Calopa', 'B01985456'),
            25 => $p(25, 'Al Mercat', 'G65721490'),
            30 => $p(30, 'Recovered', ''),
        );
    }

    private function dolibarr_thirdparties_setup(): array
    {
        $this->require_dolibarr_bridge();
        require_once __ROOT__ . 'php/bridges/dolibarr/ThirdpartiesSync.php';
        $client = $this->dolibarr_fake_client();
        $client->docs['thirdparties'] = array(
            5 => array('id' => 5, 'name' => 'BOLET BEN FET', 'ref_ext' => null, 'idprof1' => '', 'status' => 1),
            6 => array('id' => 6, 'name' => 'Can Calopa', 'ref_ext' => null, 'idprof1' => 'B01985456', 'status' => 1),
            7 => array('id' => 7, 'name' => 'Can Galderic', 'ref_ext' => null, 'idprof1' => 'G65721490', 'status' => 1),
            8 => array('id' => 8, 'name' => 'La  Rural', 'ref_ext' => null, 'idprof1' => '', 'status' => 1),
            21 => array('id' => 21, 'name' => 'Old name', 'ref_ext' => 'aixada-provider-30', 'idprof1' => '', 'status' => 1),
        );
        $store = new class($this->dolibarr_providers()) extends \Aixada\Bridge\Dolibarr\Store {
            public array $map = array('provider|4' => 5);
            public array $jobs = array();
            public function __construct(public array $providers) {}
            public function getMap(string $entity, string $aixada_id): ?int { return $this->map["{$entity}|{$aixada_id}"] ?? null; }
            public function setMap(string $entity, string $aixada_id, int $dolibarr_id): void { $this->map["{$entity}|{$aixada_id}"] = $dolibarr_id; }
            public function getAixadaId(string $entity, int $dolibarr_id): ?string
            {
                foreach ($this->map as $k => $v) {
                    [$e, $a] = explode('|', $k, 2);
                    if ($e === $entity && $v === $dolibarr_id) { return $a; }
                }
                return null;
            }
            public function getProvider(int $id): ?array { return $this->providers[$id] ?? null; }
            public function countProvidersWithNif(string $nif): int
            {
                return count(array_filter($this->providers,
                    fn($p) => \Aixada\Bridge\Dolibarr\ThirdpartiesSync::normalizeNif($p['nif']) === $nif));
            }
            public function startJob(int $job_id): void {}
            public function finishJob(int $job_id, string $status, ?string $error = null): void { $this->jobs[$job_id] = array($status, $error); }
            public function lock(string $name): bool { return true; }
            public function unlock(string $name): void {}
        };
        $sync = new \Aixada\Bridge\Dolibarr\ThirdpartiesSync($client, $store);
        return array($sync, $store, $client);
    }

    private function require_dolibarr_bridge(): void
    {
        if (version_compare(PHP_VERSION, '8.1.0') < 0) {
            $this->markTestSkipped('The Dolibarr bridge needs PHP >= 8.1');
        }
        $this->define_root();
        require_once __ROOT__ . 'php/utilities/http.php';
        require_once __ROOT__ . 'php/bridges/dolibarr/Store.php';
        require_once __ROOT__ . 'php/bridges/dolibarr/Sync.php';
        require_once __ROOT__ . 'php/bridges/dolibarr/OrdersSync.php';
        require_once __ROOT__ . 'php/bridges/dolibarr/ThirdpartiesSync.php';
        require_once __ROOT__ . 'php/bridges/dolibarr/MembersSync.php';
    }

    private function dolibarr_order(): array
    {
        return array(
            'id' => '7', 'provider_id' => '3', 'provider_name' => 'Forn',
            'date_for_order' => '2026-12-10', 'revision_status' => '1',
        );
    }

    private function dolibarr_rows(): array
    {
        $pa = array('product_id' => '10', 'product_name' => 'Pa', 'custom_product_ref' => 'PA-1',
            'iva_percent' => '4.00', 'rev_tax_percent' => '5.00', 'unit_price' => '1.23');
        $oli = array('product_id' => '11', 'product_name' => 'Oli', 'custom_product_ref' => null,
            'iva_percent' => '21.00', 'rev_tax_percent' => '5.00', 'unit_price' => '2.10');
        return array(
            $pa + array('uf_id' => '1', 'qty' => '1.5000'),
            $pa + array('uf_id' => '2', 'qty' => '2.0000'),
            $oli + array('uf_id' => '2', 'qty' => '1.0000'),
            $oli + array('uf_id' => '2', 'qty' => '0.0000'),
        );
    }

    private function dolibarr_fake_store()
    {
        $order = $this->dolibarr_order();
        $rows = $this->dolibarr_rows();
        return new class($order, $rows) extends \Aixada\Bridge\Dolibarr\Store {
            public array $map = array('provider|3' => 300, 'uf|1' => 501, 'uf|2' => 502);
            public array $jobs = array();
            public function __construct(private array $order, private array $rows) {}
            public function getMap(string $entity, string $aixada_id): ?int
            { return $this->map["{$entity}|{$aixada_id}"] ?? null; }
            public function findMaps(string $entity, string $aixada_id): array
            {
                $out = array();
                foreach ($this->map as $k => $v) {
                    [$e, $a] = explode('|', $k, 2);
                    if ($e === $entity && ($a === $aixada_id || str_starts_with($a, "{$aixada_id}-"))) {
                        $out[$a] = $v;
                    }
                }
                return $out;
            }
            public function setMap(string $entity, string $aixada_id, int $dolibarr_id): void
            { $this->map["{$entity}|{$aixada_id}"] = $dolibarr_id; }
            public function deleteMap(string $entity, string $aixada_id): void
            { unset($this->map["{$entity}|{$aixada_id}"]); }
            public function startJob(int $job_id): void {}
            public function finishJob(int $job_id, string $status, ?string $error = null): void
            { $this->jobs[$job_id] = array($status, $error); }
            public function lock(string $name): bool { return true; }
            public function unlock(string $name): void {}
            public function getOrder(int $order_id): ?array
            { return $order_id === 7 ? $this->order : null; }
            public function getOrderLines(int $order_id): array { return $this->rows; }
        };
    }

    private function dolibarr_fake_client()
    {
        return new class {
            public array $docs = array('orders' => array(), 'supplierorders' => array(), 'thirdparties' => array(), 'members' => array());
            public array $created = array('orders' => 0, 'supplierorders' => 0, 'thirdparties' => 0, 'members' => 0, 'bankaccounts' => 0);
            public array $bankaccounts = array(); // socid => list of accounts
            public int $listCalls = 0;
            public bool $recargo = false;
            public array $updated = array();
            private int $next = 1000;

            public function addOrder(array $d) { return $this->add('orders', $d); }

            // Third parties (like Dolibarr: empty list -> 404, status kept as given)
            public function addThirdparty(array $d)
            {
                $id = $this->next++;
                $this->docs['thirdparties'][$id] = array_merge(array('id' => $id, 'ref_ext' => null, 'idprof1' => '', 'status' => 1), $d);
                $this->created['thirdparties']++;
                return $id;
            }
            public function getThirdparty(int $id) { return $this->get('thirdparties', $id); }
            public function updateThirdparty(int $id, array $d) { return $this->update('thirdparties', $id, $d); }
            public function getThirdparties(array $q = array())
            {
                $this->listCalls++;
                $all = array_values($this->docs['thirdparties']);
                if (isset($q['sqlfilters'])) {
                    preg_match("/^\\(t\\.(\\w+):(=|like):'(.*)'\\)$/", $q['sqlfilters'], $m);
                    $col = array('ref_ext' => 'ref_ext', 'siren' => 'idprof1', 'nom' => 'name', 'name_alias' => 'name_alias')[$m[1]];
                    $re = '/^' . str_replace(array('%', '_'), array('.*', '.'), preg_quote($m[3], '/')) . '$/iu';
                    $all = array_values(array_filter($all, fn($t) => $m[2] === '='
                        ? (string) ($t[$col] ?? '') === $m[3]
                        : (bool) preg_match($re, (string) ($t[$col] ?? ''))));
                }
                if (!$all) {
                    throw new \Exception('{"error":{"code":404,"message":"Not Found: No third parties found"}}', 404);
                }
                return $all;
            }
            // Members, like Dolibarr 24: created as drafts (statut -1); PUT
            // copies address, zip, town, email, phone and country to the linked
            // third party; statut goes through validate()/resiliate().
            public function addMember(array $d)
            {
                $id = $this->next++;
                $this->docs['members'][$id] = array_merge(array('id' => $id, 'ref_ext' => null, 'socid' => null,
                    'user_id' => null, 'firstname' => '', 'lastname' => '', 'phone' => ''), $d, array('statut' => -1));
                $this->created['members']++;
                return $id;
            }
            public function getMember(int $id) { return $this->get('members', $id); }
            public function updateMember(int $id, array $d)
            {
                $m = $this->update('members', $id, $d);
                if (!empty($m['socid']) && isset($this->docs['thirdparties'][$m['socid']])) {
                    foreach (array('address' => 'address', 'zip' => 'zip', 'town' => 'town', 'email' => 'email',
                        'phone' => 'phone', 'country_id' => 'country_id') as $from => $to) {
                        $this->docs['thirdparties'][$m['socid']][$to] = $m[$from] ?? null;
                    }
                }
                return $m;
            }
            public function getMembers(array $q = array())
            {
                $this->listCalls++;
                $all = array_values($this->docs['members']);
                if (isset($q['sqlfilters'])) {
                    preg_match("/^\\(t\\.(\\w+):=:'?([^')]*)'?\\)$/", $q['sqlfilters'], $m);
                    $col = array('ref_ext' => 'ref_ext', 'fk_soc' => 'socid')[$m[1]];
                    $all = array_values(array_filter($all, fn($x) => (string) ($x[$col] ?? '') === $m[2]));
                }
                if (!$all) {
                    throw new \Exception('{"error":{"code":404,"message":"No member found"}}', 404);
                }
                return array_map(fn($x) => array_diff_key($x, array('user_id' => 1)), $all); // the list lacks user_id
            }
            public function getThirdpartyBankAccounts(array $q)
            {
                if (empty($this->bankaccounts[$q['id']])) {
                    throw new \Exception('{"error":{"code":404,"message":"Account not found"}}', 404);
                }
                return $this->bankaccounts[$q['id']];
            }
            public function addThirdpartyBankAccount(int $socid, array $d)
            {
                $this->bankaccounts[$socid][] = array_merge(array('id' => $this->next++, 'socid' => $socid), $d);
                $this->created['bankaccounts']++;
                return end($this->bankaccounts[$socid]);
            }
            public function updateThirdpartyBankAccount(int $socid, int $id, array $d)
            {
                foreach ($this->bankaccounts[$socid] as $i => $a) {
                    if ($a['id'] === $id) {
                        $this->bankaccounts[$socid][$i] = array_merge($a, $d);
                        $this->updated[] = array('bankaccounts', $id, $d);
                        return $this->bankaccounts[$socid][$i];
                    }
                }
                throw new \Exception('{"error":{"code":404,"message":"Not found"}}', 404);
            }

            public function addSupplierOrder(array $d) { return $this->add('supplierorders', $d); }
            public function getOrder(int $id) { return $this->get('orders', $id); }
            public function getSupplierOrder(int $id) { return $this->get('supplierorders', $id); }
            public function getOrders(array $q) { return $this->find('orders', $q); }
            public function getSupplierOrders(array $q) { return $this->find('supplierorders', $q); }
            public function deleteOrder(int $id) { unset($this->docs['orders'][$id]); return true; }
            public function updateOrder(int $id, array $d) { return $this->update('orders', $id, $d); }
            public function updateSupplierOrder(int $id, array $d) { return $this->update('supplierorders', $id, $d); }
            public function deleteSupplierOrder(int $id) { unset($this->docs['supplierorders'][$id]); return true; }

            // Computes totals the way Dolibarr does by default (per line).
            private function add(string $type, array $d)
            {
                $M = '\Aixada\Bridge\Dolibarr\Money';
                $ht = $tva = $lt1 = 0;
                foreach ($d['lines'] as $l) {
                    $line = $M::mulRound($M::toCents($l['subprice']), $M::toUnits4($l['qty']), 10000);
                    $ht += $line;
                    $tva += $M::mulRound($line, $M::toBasisPoints($l['tva_tx']), 10000);
                    if ($this->recargo) {
                        // Dolibarr ignores localtax1_tx and uses its VAT dictionary (ES).
                        $re = array('0.00' => 0, '4.00' => 50, '10.00' => 140, '21.00' => 520)[$l['tva_tx']];
                        $lt1 += $M::mulRound($line, $re, 10000);
                    }
                }
                $id = $this->next++;
                // Like Dolibarr 24: supplier orders drop ref_ext on create and
                // take their date from date_commande (the API overwrites 'date').
                $is_supplier = $type === 'supplierorders';
                $this->docs[$type][$id] = array('id' => $id, 'status' => 0,
                    'ref_ext' => $is_supplier ? null : $d['ref_ext'],
                    'date' => $is_supplier ? ($d['date_commande'] ?? time()) : $d['date'],
                    'total_ht' => $M::format($ht) . '000000', 'total_tva' => $M::format($tva),
                    'total_localtax1' => $M::format($lt1));
                $this->created[$type]++;
                return $id;
            }

            private function update(string $type, int $id, array $d)
            {
                $this->get($type, $id);
                $this->docs[$type][$id] = array_merge($this->docs[$type][$id], $d);
                $this->updated[] = array($type, $id, $d);
                return $this->get($type, $id);
            }

            private function get(string $type, int $id)
            {
                if (!isset($this->docs[$type][$id])) {
                    throw new \Exception('{"error":{"code":404,"message":"Not found"}}', 404);
                }
                $doc = $this->docs[$type][$id];
                if ($type === 'supplierorders') {
                    $doc['ref_ext'] = null; // Like Dolibarr 24: fetch() does not read it.
                }
                return $doc;
            }

            private function find(string $type, array $q)
            {
                preg_match("/t\\.ref_ext:=:'([^']*)'/", $q['sqlfilters'], $m);
                $out = array_values(array_filter($this->docs[$type], fn($d) => $d['ref_ext'] === $m[1]));
                if (!$out) {
                    throw new \Exception('{"error":{"code":404,"message":"No order found"}}', 404);
                }
                return $out;
            }
        };
    }

    //———————————————— Funciones internas para los test —————————————————————————

    // Definir __ROOT__ y DS tal como lo hace Aixada
    private function define_root()
    {
        if(! defined('__ROOT__')) {
            $f_root = dirname(dirname(__FILE__)). '/';

            // Los modulos de Aixada usan las constantes DS i __ROOT__
            define('DS', DIRECTORY_SEPARATOR);
            define('__ROOT__', $f_root);
        }
    }

    // Abrir la base de datos y mantener una buena gestión output buffers.
    private function get_db()
    {
        $already_required = defined('__ROOT__');

        if(! $already_required) {
            $this->define_root();

            // database.php ya se encarga de hacer los require_once que necesiste
            require_once __ROOT__ . "php/inc/database.php";
        }

        $db = DBWrap::get_instance();

        // php/inc/database.php abre con ob_start();
        // Lo cerramos para que PHPUnit concluya bien
        if(! $already_required) {
            ob_end_flush();
        }

        return $db;
    }

    // Trick to force some config parameters
    function put_config($forced_cfg) {
        $cfg = configuration_vars::get_instance();
        foreach ($forced_cfg as $k => $v) {
            $cfg->$k = $v;
        }
    }
}
