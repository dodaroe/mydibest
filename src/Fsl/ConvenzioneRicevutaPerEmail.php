<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Anagrafi\ServizioScuole;
use App\Anagrafi\Testi;

/**
 * La convenzione che la scuola ha mandato per email (convenzione firmata in PAdES e Allegato A): l'ufficio la carica dalla scheda della scuola e
 * da lì parte l'iter di sempre (controllo, «Invia al protocollo» in entrata, firma del Direttore), come se la scuola l'avesse caricata dal suo link.
 *
 *  - Se c'è già una compilazione in corso che aspetta il file (avviata, compilata o rifiutata), i file vanno lì: non se ne apre una seconda.
 *  - Se ce n'è una già più avanti (caricata, presa in carico, alla firma…), non si carica niente: si continua da quella.
 *  - Altrimenti si apre una compilazione nuova, con i dati della scuola presi dall'anagrafe (servono a Titulus: denominazione, codice, PEC, codice fiscale).
 *
 * Il codice fiscale dell'istituto è obbligatorio (Titulus lo vuole per la firma in partenza): quello scritto dall'ufficio va nell'anagrafe; se non lo
 * scrive vale quello che l'anagrafe ha già.
 *
 * I file si controllano PRIMA di aprire la compilazione (gli stessi controlli del caricamento della scuola): un file sbagliato non lascia niente.
 * Non parte nessuna email: la scuola non ha fatto niente dal portale, l'ufficio sa già tutto.
 */
final class ConvenzioneRicevutaPerEmail
{
    public function __construct(
        private ConvenzioneCompilataRepository $compilate,
        private ServizioConvenzioneFirmata $firmata,
        private ServizioScuole $scuole,
        private PecScuola $pec,
    ) {
    }

    /**
     * @param string $codiceScuola codice meccanografico della scheda (istituto o sede)
     * @param string $pdf convenzione firmata dalla scuola (PDF PAdES)
     * @param string $allegato Allegato A (PDF, anche senza firma)
     * @param string $emailReferente facoltativa: l'email della scuola a cui scrivere per questa convenzione ('' = nessuna)
     * @param string $da chi carica (email dell'operatore)
     * @param string $cf codice fiscale dell'istituto ('' = quello già nell'anagrafe, se c'è)
     * @return array{errore: ?string, id: int, nuova: bool}
     */
    public function carica(string $codiceScuola, string $pdf, string $allegato, string $emailReferente, string $da, string $cf = ''): array
    {
        $no = static fn (string $e): array => ['errore' => $e, 'id' => 0, 'nuova' => false];
        $istituto = $this->scuole->codiceIstituto($codiceScuola);
        $riga = $istituto !== '' ? $this->scuole->perCodice($istituto) : null;
        if (!$riga) {
            return $no("La scuola non è nell'anagrafe: abbinala prima all'anagrafe, poi carica la convenzione.");
        }
        $email = mb_strtolower(trim($emailReferente));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $no("L'email del referente non è valida (puoi anche lasciarla vuota).");
        }
        $errore = $this->firmata->erroreFileScuola($pdf, $allegato);
        if ($errore !== null) {
            return $no($errore);
        }
        $cf = ServizioScuole::pulisciCodiceFiscale($cf) ?: $this->scuole->codiceFiscale($istituto);
        if (($errore = ServizioScuole::erroreCodiceFiscale($cf)) !== null) {
            return $no($errore);
        }
        if ($cf !== $this->scuole->codiceFiscale($istituto) && ($errore = $this->scuole->salvaCodiceFiscale($istituto, $cf)) !== null) {
            return $no($errore);
        }

        try {
            $scelta = $this->compilate->sottoBlocco($istituto, function () use ($istituto, $riga, $email, $da): array {
                foreach ($this->compilate->inCorsoDellIstituto($istituto) as $c) {
                    if (!ServizioConvenzioneFirmata::caricabile($c)) {
                        return ['errore' => "Per questa scuola c'è già una convenzione nell'iter (compilazione n. " . (int) $c['id'] . '): continua da quella, qui sotto.', 'cc' => null, 'nuova' => false];
                    }
                }
                $inAttesa = $this->compilate->inCorsoDellIstituto($istituto)[0] ?? null;
                if ($inAttesa !== null) {
                    if (trim((string) ($inAttesa['dati_json'] ?? '')) === '') {
                        $this->compilate->salvaDati((int) $inAttesa['id'], $this->datiScuola($istituto, $riga), $inAttesa['logo'] ?? null, (string) (($inAttesa['email'] ?? '') ?: $email));
                    }

                    return ['errore' => null, 'cc' => $this->compilate->perId((int) $inAttesa['id']), 'nuova' => false];
                }
                $cc = $this->compilate->crea(bin2hex(random_bytes(16)), $istituto, 0, $email, null, []);
                if (!$cc) {
                    return ['errore' => 'Non riesco ad aprire la convenzione: riprova.', 'cc' => null, 'nuova' => false];
                }
                $this->compilate->salvaDati((int) $cc['id'], $this->datiScuola($istituto, $riga), null, $email);
                $this->compilate->segnaAvvio((int) $cc['id'], mb_substr(($da !== '' ? $da : 'ufficio') . ' (file arrivati per email)', 0, 255));

                return ['errore' => null, 'cc' => $this->compilate->perId((int) $cc['id']), 'nuova' => true];
            });
        } catch (BloccoOccupato $e) {
            return $no($e->getMessage());
        }
        if ($scelta['errore'] !== null || !$scelta['cc']) {
            return $no((string) ($scelta['errore'] ?? 'Non riesco ad aprire la convenzione: riprova.'));
        }
        $cc = $scelta['cc'];
        $errore = $this->firmata->carica($cc, $pdf, $allegato, true);
        if ($errore !== null) {
            if ($scelta['nuova']) {
                $this->compilate->eliminaSenzaFile((int) $cc['id']);
            }

            return $no($errore);
        }

        return ['errore' => null, 'id' => (int) $cc['id'], 'nuova' => $scelta['nuova']];
    }

    /** I dati della scuola per la compilazione (gli stessi campi del modulo online che legge Titulus), dall'anagrafe. @param array<string, mixed> $riga */
    private function datiScuola(string $istituto, array $riga): string
    {
        $scuola = [
            'denominazione' => Testi::maiuscoleScuola((string) (($riga['istituto_denominazione'] ?? '') ?: ($riga['denominazione'] ?? ''))),
            'codice' => $istituto, 'comune' => Testi::maiuscoleScuola((string) ($riga['comune'] ?? '')),
            'indirizzo' => Testi::maiuscoleScuola((string) ($riga['indirizzo'] ?? '')) . (!empty($riga['cap']) ? ', ' . $riga['cap'] : ''),
            'cf' => $this->scuole->codiceFiscale($istituto), 'dirigente' => '', 'luogo_nascita' => '', 'data_nascita' => '', 'dir_cf' => '',
            'pec' => $this->pec->indirizzo($istituto), 'email' => (string) ($riga['email'] ?? ''),
        ];

        return (string) json_encode(['scuola' => $scuola, 'attivita' => [], 'ricevuta_per_email' => true], JSON_UNESCAPED_UNICODE);
    }
}
