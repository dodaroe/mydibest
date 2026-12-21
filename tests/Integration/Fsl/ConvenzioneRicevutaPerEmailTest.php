<?php

declare(strict_types=1);

namespace Tests\Integration\Fsl;

use App\Core\Sito;
use App\Fsl\ConvenzioneRicevutaPerEmail;
use App\Fsl\Costanti;

/** La convenzione arrivata per email: l'ufficio la carica dalla scheda della scuola e la convenzione entra nell'iter al passo «Controlla la convenzione». */
final class ConvenzioneRicevutaPerEmailTest extends FslBase
{
    /** Un codice fiscale di prova con la cifra di controllo giusta */
    private const CF = '12345678903';

    private string $radiceProva;

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceProva = sys_get_temp_dir() . '/fsl_ricevuta_' . bin2hex(random_bytes(4));
        mkdir($this->radiceProva . '/uploads/convenzioni_compilate', 0755, true);
        $this->c->istanza(Sito::class, new Sito($this->radiceProva, 'https://portale.test/eventi'));
        $this->db->esegui("INSERT INTO scuole (codice, denominazione, istituto_codice, istituto_denominazione, comune, provincia, indirizzo, cap, email, pec) VALUES
            ('CSIS00001A', 'ISTITUTO GALILEI', 'CSIS00001A', 'ISTITUTO GALILEI', 'COSENZA', 'CS', 'VIA ROMA 1', '87100', 'csis00001a@istruzione.it', 'csis00001a@pec.istruzione.it')");
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (1, 'admin@x.it', 1)");
    }

    protected function tearDown(): void
    {
        $this->togli($this->radiceProva);
    }

    private function togli(string $d): void
    {
        foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (in_array(basename($f), ['.', '..'], true)) {
                continue;
            }
            is_dir($f) ? $this->togli($f) : @unlink($f);
        }
        @rmdir($d);
    }

    private function firmato(): string
    {
        return "%PDF-1.7\nFIRMATO\n%%EOF";
    }

    private function allegato(): string
    {
        return "%PDF-1.7\nAllegato A\n%%EOF";
    }

    public function testApreLaCompilazioneGiaCaricataConIDatiDellAnagrafeESenzaEmail(): void
    {
        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSPS00001A', $this->firmato(), $this->allegato(), 'Referente@Scuola.it', 'admin@x.it', self::CF);

        $this->assertNull($es['errore']);
        $this->assertTrue($es['nuova']);
        $r = $this->riga('convenzioni_compilate', $es['id']);
        $this->assertSame(Costanti::ITER_CARICATA, $r['stato_iter'], "entra nell'iter al passo «Controlla la convenzione»");
        $this->assertSame('CSIS00001A', $r['scuola_codice']);
        $this->assertSame('referente@scuola.it', $r['email']);
        $this->assertFileExists($this->radiceProva . '/' . $r['file_firmato']);
        $this->assertFileExists($this->radiceProva . '/' . $r['file_allegato_scuola']);
        $dati = json_decode((string) $r['dati_json'], true);
        $this->assertSame('CSIS00001A', $dati['scuola']['codice']);
        $this->assertSame('csis00001a@pec.istruzione.it', $dati['scuola']['pec'], 'Titulus legge la PEC della scuola dai dati della compilazione');
        $this->assertSame(self::CF, $dati['scuola']['cf'], 'e il codice fiscale, che vuole per il documento in partenza');
        $this->assertSame(self::CF, (string) $this->db->valore("SELECT codice_fiscale FROM scuole WHERE codice = 'CSIS00001A'"), 'il codice fiscale scritto dall\'ufficio va nell\'anagrafe');
        $this->assertNotSame('', $dati['scuola']['denominazione']);
        $this->assertSame([], $this->mailer->inviate, 'nessuna email: né alla scuola né all\'ufficio');
    }

    public function testUnFileSenzaFirmaNonLasciaNiente(): void
    {
        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSPS00001A', "%PDF-1.7\nsenza firma\n%%EOF", $this->allegato(), '', 'admin@x.it');

        $this->assertNotNull($es['errore']);
        $this->assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));
    }

    public function testSenzaAllegatoANonCarica(): void
    {
        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSPS00001A', $this->firmato(), '', '', 'admin@x.it');

        $this->assertStringContainsString('Allegato A', (string) $es['errore']);
        $this->assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));
    }

    public function testUsaLaCompilazioneGiaAvviataCheAspettaIlFile(): void
    {
        $id = $this->db->inserisci("INSERT INTO convenzioni_compilate (token, scuola_codice, email, dati_json, stato_iter) VALUES ('t1', 'CSIS00001A', 'ref@scuola.it', '{\"scuola\":{\"denominazione\":\"Liceo\"}}', '')");

        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it', self::CF);

        $this->assertNull($es['errore']);
        $this->assertSame($id, $es['id']);
        $this->assertFalse($es['nuova']);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));
        $r = $this->riga('convenzioni_compilate', $id);
        $this->assertSame(Costanti::ITER_CARICATA, $r['stato_iter']);
        $this->assertSame('{"scuola":{"denominazione":"Liceo"}}', $r['dati_json'], 'i dati che la scuola aveva già scritto restano');
    }

    public function testNonToccaUnaConvenzioneGiaNellIter(): void
    {
        $this->db->esegui("INSERT INTO convenzioni_compilate (token, scuola_codice, email, dati_json, stato_iter) VALUES ('t1', 'CSIS00001A', 'ref@scuola.it', '{}', 'in_carico')");

        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it', self::CF);

        $this->assertStringContainsString("già una convenzione nell'iter", (string) $es['errore']);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));
    }

    public function testScuolaFuoriAnagrafeOEmailSbagliata(): void
    {
        $s = $this->servizio(ConvenzioneRicevutaPerEmail::class);

        $this->assertNotNull($s->carica('ZZZZ99999Z', $this->firmato(), $this->allegato(), '', 'admin@x.it')['errore']);
        $this->assertNotNull($s->carica('CSIS00001A', $this->firmato(), $this->allegato(), 'non-una-email', 'admin@x.it')['errore']);
        $this->assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));
    }

    public function testSenzaCodiceFiscaleNonCaricaMaSeLAnagrafeLoHaBasta(): void
    {
        $s = $this->servizio(ConvenzioneRicevutaPerEmail::class);

        $this->assertStringContainsString('codice fiscale', (string) $s->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it')['errore']);
        $this->assertStringContainsString('codice meccanografico', (string) $s->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it', 'CSIS00001A')['errore']);
        $this->assertStringContainsString('controllo', (string) $s->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it', '12345678901')['errore']);
        $this->assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_compilate'));

        $this->db->esegui("UPDATE scuole SET codice_fiscale = ? WHERE codice = 'CSIS00001A'", [self::CF]);
        $es = $this->servizio(ConvenzioneRicevutaPerEmail::class)->carica('CSIS00001A', $this->firmato(), $this->allegato(), '', 'admin@x.it');
        $this->assertNull($es['errore']);
        $this->assertSame(self::CF, json_decode((string) $this->riga('convenzioni_compilate', $es['id'])['dati_json'], true)['scuola']['cf']);
    }
}
