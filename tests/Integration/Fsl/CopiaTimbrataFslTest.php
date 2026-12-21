<?php

declare(strict_types=1);

namespace Tests\Integration\Fsl;

use App\Core\Sito;
use App\Fsl\Costanti;
use App\Fsl\ProtocollaDefinitivaFslInTitulus;
use App\Fsl\ServizioConvenzioneFirmata;
use App\Infrastructure\Pdf\Documento;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Infrastructure\Sicurezza\Cifratura;
use Tests\Doppi\FirmeFinte;
use Tests\Doppi\TitulusFintoFsl;
use Unical\Titulus\FabbricaClienteTitulus;

/**
 * La copia del PDF firmato dal Direttore con la stampigliatura di protocollo («copia per consultazione») si fa anche quando il numero è scritto a mano
 * e quando il file arriva da Titulus; «Crea la copia timbrata» la fa per le convenzioni già registrate senza. Il PDF firmato non cambia mai.
 * Titulus è sempre il finto: nessuna chiamata vera.
 */
final class CopiaTimbrataFslTest extends FslBase
{
    private string $radiceProva;
    private TitulusFintoFsl $titulus;
    private const DIR = 'uploads/convenzioni/dir.pdf';
    private const TIMBRO = '(UCALPRG Prot. n. 0316311 del 21/12/2026 - copia per consultazione) Tj';
    private const DATI = '{"scuola":{"denominazione":"Liceo Galilei","codice":"CSPS00001A","cf":"80001230780","pec":"liceo@pec.it","indirizzo":"Via Roma 1","comune":"Cosenza"}}';

    protected function tabelle(): array
    {
        $titulus = [];
        foreach (['titulus_config', 'titulus_regole', 'titulus_cc', 'titulus_invii', 'titulus_voci_indice'] as $t) {
            $titulus[$t] = self::tabellaVera($t);
        }

        return parent::tabelle() + $titulus;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceProva = sys_get_temp_dir() . '/fsl_timbro_' . bin2hex(random_bytes(4));
        mkdir($this->radiceProva . '/uploads/convenzioni', 0755, true);
        mkdir($this->radiceProva . '/uploads/convenzioni_compilate/firmate', 0755, true);
        $this->c->istanza(Sito::class, new Sito($this->radiceProva, 'https://portale.test/eventi'));
        $this->c->istanza(VerificaFirme::class, new FirmeFinte());
        \App\Protocollo\Registrazione::registra($this->c);
        $this->titulus = new TitulusFintoFsl();
        $this->c->istanza(FabbricaClienteTitulus::class, $this->titulus);
        $cifratura = new Cifratura('una-frase-lunga-almeno-sedici');
        $this->c->istanza(Cifratura::class, $cifratura);
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (1, 'admin@x.it', 1)");
        $this->db->esegui("INSERT INTO titulus_config (id, attivo, url_ws, username, aoo, password_cifrata) VALUES (1, 1, 'https://titulus-unical.pp.cineca.it/titulus_ws/services/Titulus4?wsdl', 'portale', 'ABC', ?)", [$cifratura->cifra('segreta')]);
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, uo, cod_titolario) VALUES ('Definitivo', 'convenzione_fsl_definitivo', 'partenza', '2014', '3/2')");
        $this->impostaDirettore('Prof. Mario Bianchi', 'direttore@unical.it', 'bnchmr60a01h501x');
    }

    protected function tearDown(): void
    {
        $this->rimuovi($this->radiceProva);
    }

    private function rimuovi(string $d): void
    {
        foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (basename($f) === '.' || basename($f) === '..') {
                continue;
            }
            is_dir($f) ? $this->rimuovi($f) : @unlink($f);
        }
        @rmdir($d);
    }

    // ---- attrezzi ------------------------------------------------------------------------------------------------------------------

    /** Un PDF vero (si può stampigliare) firmato dalla scuola e dal Direttore: per FirmeFinte ogni «%%FIRMA» è una firma. */
    private function pdfFirmato(): string
    {
        $d = new Documento();
        $d->paragrafo('Convenzione di Formazione Scuola Lavoro');

        return $d->pdf() . "\n%%FIRMA scuola\n%%FIRMA direttore\n";
    }

    /** Convenzione firmata dal Direttore sul portale; $pdf = il suo PDF (di base uno vero, che si può stampigliare). */
    private function firmata(?string $pdf = null): int
    {
        file_put_contents($this->radiceProva . '/' . self::DIR, $pdf ?? $this->pdfFirmato());
        file_put_contents($this->radiceProva . '/uploads/convenzioni_compilate/firmate/all.pdf', "%PDF-1.7\nAllegato A\n%%EOF");
        $campi = ['token' => 'tok' . bin2hex(random_bytes(3)), 'scuola_codice' => 'CSPS00001A', 'prenotazione_id' => 1, 'email' => 'scuola@x.it', 'dati_json' => self::DATI,
            'stato_iter' => 'firmata_direttore', 'file_definitivo' => self::DIR, 'file_allegato_scuola' => 'uploads/convenzioni_compilate/firmate/all.pdf',
            'firmata_direttore_il' => '2026-12-21 11:00:00', 'valida_dal' => '2026-12-21', 'valida_al' => '2027-12-20', 'docenti_json' => '[]'];

        return $this->db->inserisci('INSERT INTO convenzioni_compilate (' . implode(',', array_keys($campi)) . ') VALUES (' . implode(',', array_fill(0, count($campi), '?')) . ')', array_values($campi));
    }

    /** @return array<string, mixed> */
    private function cc(int $id): array
    {
        return $this->riga('convenzioni_compilate', $id) ?? [];
    }

    private function fileDelRegistro(int $id): string
    {
        return (string) $this->db->valore('SELECT file_convenzione FROM convenzioni_scuole WHERE id = ?', [(int) $this->cc($id)['convenzione_id']]);
    }

    private function contenuto(string $relativo): string
    {
        return (string) file_get_contents($this->radiceProva . '/' . $relativo);
    }

    private function firmataSrv(): ServizioConvenzioneFirmata
    {
        return $this->servizio(ServizioConvenzioneFirmata::class);
    }

    /** «Registra il numero a mano», senza file. @return array<string, mixed> */
    private function numeroAMano(int $id): array
    {
        return $this->servizio(ProtocollaDefinitivaFslInTitulus::class)->completaAMano($id, '', [
            'protocollo' => '2026-UCALPRG-0316311', 'protocollo_data' => '2026-12-21', 'data_stipula' => '2026-12-21', 'scadenza' => '2027-12-20', 'docenti' => [],
        ], 'admin@x.it');
    }

    // ---- numero scritto a mano ------------------------------------------------------------------------------------------------------

    public function testIlNumeroScrittoAManoFaLaCopiaTimbrata(): void
    {
        $id = $this->firmata();
        $firmato = $this->contenuto(self::DIR);

        $r = $this->numeroAMano($id);

        $this->assertNull($r['errore'], (string) $r['errore']);
        $cc = $this->cc($id);
        $this->assertSame('protocollata', $cc['stato_iter']);
        $this->assertSame(Costanti::PROTOCOLLATO_COPIA, (int) $cc['protocollato_da_titulus']);
        $copia = $this->contenuto((string) $cc['file_protocollato']);
        $this->assertStringStartsWith($firmato, $copia, 'la stampigliatura è in coda: i byte firmati non cambiano');
        $this->assertStringContainsString(self::TIMBRO, $copia);
        // il registro ha la sua copia, uguale; il PDF del Direttore resta com'era
        $this->assertNotSame(self::DIR, $this->fileDelRegistro($id));
        $this->assertNotSame($cc['file_protocollato'], $this->fileDelRegistro($id), 'i file non si condividono tra due righe');
        $this->assertSame($copia, $this->contenuto($this->fileDelRegistro($id)));
        $this->assertSame($firmato, $this->contenuto(self::DIR), 'il PDF firmato non si tocca mai');
        // per la scuola vale la copia timbrata
        $this->assertSame($copia, (string) file_get_contents((string) $this->firmataSrv()->documentoProtocollatoPerScuola($id)['percorso']));
        $this->assertFalse(ServizioConvenzioneFirmata::puoTimbrare($cc), 'la copia c\'è già');
        $this->assertSame(0, $this->titulus->salvataggi);
    }

    public function testConUnPdfCheNonSiStampigliaVaQuelloDelDirettoreComePrima(): void
    {
        $id = $this->firmata("%PDF-1.7\n1 0 obj<<>>endobj\n%%FIRMA direttore\n%%EOF");

        $this->assertNull($this->numeroAMano($id)['errore']);

        $cc = $this->cc($id);
        $this->assertNull($cc['file_protocollato']);
        $this->assertSame(self::DIR, $this->fileDelRegistro($id));
        $this->assertTrue(ServizioConvenzioneFirmata::puoTimbrare($cc), 'il pulsante resta: l\'ufficio può riprovare o caricare il file');
        $this->assertStringContainsString('non permette', (string) $this->firmataSrv()->creaCopiaTimbrata($id));
    }

    public function testIlProtocolloAutomaticoFaLaCopiaComePrima(): void
    {
        $id = $this->firmata();
        $firmato = $this->contenuto(self::DIR);

        $r = $this->servizio(ProtocollaDefinitivaFslInTitulus::class)->protocolla($id, ['data_stipula' => '2026-12-21', 'scadenza' => '2027-12-20', 'docenti' => []], '', 'admin@x.it', 1);

        $this->assertNull($r['errore'], (string) $r['errore']);
        $this->assertSame($firmato, $this->titulus->ultimo, 'a Titulus va il PDF firmato, senza stampigliatura');
        $cc = $this->cc($id);
        $this->assertSame(Costanti::PROTOCOLLATO_COPIA, (int) $cc['protocollato_da_titulus']);
        $copia = $this->contenuto($this->fileDelRegistro($id));
        $this->assertStringStartsWith($firmato, $copia);
        $this->assertStringContainsString('copia per consultazione) Tj', $copia);
        $this->assertSame($copia, $this->contenuto((string) $cc['file_protocollato']));
        $this->assertSame($firmato, $this->contenuto(self::DIR));
    }

    // ---- «Crea la copia timbrata» -------------------------------------------------------------------------------------------------

    public function testCreaLaCopiaTimbrataPerUnaConvenzioneRegistrataSenza(): void
    {
        $id = $this->firmata();
        $firmato = $this->contenuto(self::DIR);
        $this->assertNull($this->numeroAMano($id)['errore']);
        // come la n. 14: registrata prima di questa versione, nel registro c'è il PDF del Direttore e nessun documento protocollato
        $this->db->esegui('UPDATE convenzioni_compilate SET file_protocollato = NULL, protocollato_da_titulus = 0, protocollo = ? WHERE id = ?', ['2026-UCALPRG-0316311 del 21/12/2026', $id]);
        $this->db->esegui('UPDATE convenzioni_scuole SET file_convenzione = ? WHERE id = ?', [self::DIR, (int) $this->cc($id)['convenzione_id']]);
        $this->assertTrue(ServizioConvenzioneFirmata::puoTimbrare($this->cc($id)));

        $this->assertNull($this->firmataSrv()->creaCopiaTimbrata($id));

        $cc = $this->cc($id);
        $this->assertSame(Costanti::PROTOCOLLATO_COPIA, (int) $cc['protocollato_da_titulus']);
        $copia = $this->contenuto((string) $cc['file_protocollato']);
        $this->assertStringContainsString(self::TIMBRO, $copia, 'la data in coda al numero non entra due volte');
        $this->assertNotSame(self::DIR, $this->fileDelRegistro($id));
        $this->assertSame($copia, $this->contenuto($this->fileDelRegistro($id)));
        $this->assertFileExists($this->radiceProva . '/' . self::DIR, 'il PDF del Direttore che era nel registro non si cancella');
        $this->assertSame($firmato, $this->contenuto(self::DIR));
        $this->assertStringContainsString('c\'è già', (string) $this->firmataSrv()->creaCopiaTimbrata($id));
    }

    public function testLaCopiaNonScavalcaIlDocumentoCaricatoDallUfficio(): void
    {
        $id = $this->firmata();
        $this->assertNull($this->numeroAMano($id)['errore']);
        $this->assertNull($this->firmataSrv()->caricaProtocollato($id, "%PDF-1.7\nprotocollato dall'ufficio\n%%EOF"));

        $cc = $this->cc($id);
        $this->assertSame(Costanti::PROTOCOLLATO_UFFICIO, (int) $cc['protocollato_da_titulus']);
        $this->assertFalse(ServizioConvenzioneFirmata::puoTimbrare($cc));
        $this->assertStringContainsString('caricato dall\'ufficio', (string) $this->firmataSrv()->creaCopiaTimbrata($id));
        $this->assertStringContainsString("protocollato dall'ufficio", $this->contenuto($this->fileDelRegistro($id)));
    }

    public function testSoloPerLeConvenzioniRegistrate(): void
    {
        $id = $this->firmata();
        $this->assertStringContainsString('già protocollata', (string) $this->firmataSrv()->creaCopiaTimbrata($id));
        $this->assertFalse(ServizioConvenzioneFirmata::puoTimbrare($this->cc($id)));
    }

    // ---- file ripreso da Titulus (iter concluso) ------------------------------------------------------------------------------------

    public function testDaTitulusIlDocumentoProtocollatoELaCopiaTimbrata(): void
    {
        $id = $this->firmata();
        $this->db->esegui("UPDATE convenzioni_compilate SET stato_iter = 'protocollata', file_definitivo = NULL WHERE id = ?", [$id]);
        $daTitulus = $this->pdfFirmato();
        $copia = $this->firmataSrv()->copiaTimbrata($daTitulus, '2026-UCALPRG-0316311', '2026-12-21');
        $this->assertNotNull($copia);

        $this->assertNull($this->firmataSrv()->conservaFileDiTitulus($id, $daTitulus, $copia));

        $cc = $this->cc($id);
        $this->assertSame(Costanti::PROTOCOLLATO_COPIA, (int) $cc['protocollato_da_titulus']);
        $this->assertSame($copia, $this->contenuto((string) $cc['file_protocollato']));
        $this->assertSame($daTitulus, $this->contenuto((string) $cc['file_originale']), 'l\'originale di Titulus resta senza stampigliatura');
        $this->assertSame($daTitulus, $this->contenuto((string) $cc['file_definitivo']));
    }

    public function testDaTitulusSenzaCopiaRestaIlFileDiTitulus(): void
    {
        $id = $this->firmata();
        $this->db->esegui("UPDATE convenzioni_compilate SET stato_iter = 'protocollata', file_definitivo = NULL WHERE id = ?", [$id]);
        $daTitulus = "%PDF-1.7\nnon si stampiglia\n%%FIRMA\n%%EOF";
        $this->assertNull($this->firmataSrv()->copiaTimbrata($daTitulus, '2026-UCALPRG-0316311', '2026-12-21'));

        $this->assertNull($this->firmataSrv()->conservaFileDiTitulus($id, $daTitulus));

        $cc = $this->cc($id);
        $this->assertSame(Costanti::PROTOCOLLATO_TITULUS, (int) $cc['protocollato_da_titulus']);
        $this->assertSame($daTitulus, $this->contenuto((string) $cc['file_protocollato']));
        $this->assertTrue(ServizioConvenzioneFirmata::puoTimbrare($cc), 'il file di Titulus senza timbro si può ancora timbrare');
    }
}
