<?php

/**
 * @file
 * Verifica dell'approvazione del verbale nella seduta successiva.
 *
 *   ddev drush php:script web/modules/custom/psiphos/tests/manuale/verifica_approvazione.php
 *
 * Il Collegio dei docenti approva di regola il verbale nella seduta
 * successiva. Finita la redazione il segretario lo mette a disposizione: i
 * componenti lo leggono, il testo si blocca, gli estratti delle delibere si
 * sigillano subito. Il verbale si sigilla quando l'organo lo approva.
 */

declare(strict_types=1);

require_once __DIR__ . '/comune.php';

use Drupal\psiphos\Entity\Delibera;
use Drupal\psiphos\Entity\Presenza;
use Drupal\psiphos\Entity\PuntoOdg;
use Drupal\psiphos\Entity\Seduta;
use Drupal\psiphos\Entity\Verbale;
use Drupal\psiphos\Enum\RegolaMaggioranza;
use Drupal\psiphos\Enum\SchemaScheda;
use Drupal\psiphos\Enum\StatoDelibera;
use Drupal\psiphos\Enum\StatoPresenza;
use Drupal\psiphos\Enum\StatoSeduta;
use Drupal\psiphos\Enum\StatoVerbale;
use Drupal\psiphos\Enum\TipoOrgano;
use Drupal\psiphos\Enum\TipoVoto;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

final class EsitiApprovazione {
  public static int $superate = 0;
  public static int $fallite = 0;

  public static function verifica(string $descrizione, bool $condizione): void {
    $condizione ? self::$superate++ : self::$fallite++;
    echo ($condizione ? "  ok   " : "  FAIL ") . $descrizione . "\n";
  }

  public static function bloccata(string $descrizione, callable $azione, string $classeAttesa): void {
    try {
      $azione();
      self::verifica($descrizione, FALSE);
    }
    catch (\Throwable $eccezione) {
      // Il salvataggio avvolge l'eccezione dell'entità in una propria: si
      // cerca quella attesa lungo la catena.
      for ($corrente = $eccezione; $corrente !== NULL; $corrente = $corrente->getPrevious()) {
        if ($corrente instanceof $classeAttesa) {
          self::verifica($descrizione, TRUE);
          return;
        }
      }
      self::verifica(sprintf('%s [attesa %s, ottenuta %s]', $descrizione, $classeAttesa, get_class($eccezione)), FALSE);
    }
  }
}

$gestoreEntita = \Drupal::entityTypeManager();
$urna = \Drupal::service('psiphos.urna');
$scrutinio = \Drupal::service('psiphos.scrutinio');
$verbalizzazione = \Drupal::service('psiphos.verbalizzazione');
$approvazione = \Drupal::service('psiphos.approvazione_verbali');
$costruttoreAtto = \Drupal::service('psiphos.costruttore_atto');
$costruttore = \Drupal::service('psiphos.costruttore_verbale');
$controlloVerbale = \Drupal::service('psiphos.accesso_verbale_seduta');
$commutatore = \Drupal::service('account_switcher');

ProvaPsiphos::esigiAmbienteDiProva($extra ?? []);
ProvaPsiphos::ripulisci();

$ricarica = static fn (string $tipo, $entita) => $gestoreEntita->getStorage($tipo)->loadUnchanged($entita->id());

// Dentro una sola esecuzione Drupal ricorda le risposte di accesso per
// entità: cambiato lo stato del verbale, vanno dimenticate, come accade da
// sé fra una richiesta e l'altra.
$legge = static function (Verbale $verbale, User $chi) use ($gestoreEntita, $controlloVerbale): bool {
  $gestoreEntita->getAccessControlHandler('psiphos_verbale')->resetCache();
  $seduta = $verbale->seduta();

  return $verbale->access('view', $chi) && $seduta !== NULL && $controlloVerbale->access($seduta, $chi)->isAllowed();
};

$lettore = Role::load('psiphos_prova_lettore') ?? Role::create(['id' => 'psiphos_prova_lettore', 'label' => 'Lettore di prova']);
$lettore->grantPermission('psiphos partecipare seduta');
$lettore->grantPermission('psiphos visualizzare verbali');
$lettore->grantPermission('psiphos verbalizzare');
$lettore->save();

$utenti = [];
for ($indice = 1; $indice <= 5; $indice++) {
  $utente = User::create([
    'name' => "psiphos_prova_$indice",
    'mail' => "psiphos_prova_$indice@example.test",
    'status' => 1,
    'roles' => ['psiphos_prova_lettore'],
  ]);
  $utente->save();
  $utenti[] = $utente;
}
$estraneo = User::create([
  'name' => 'psiphos_prova_estraneo',
  'mail' => 'psiphos_prova_estraneo@example.test',
  'status' => 1,
  'roles' => ['psiphos_prova_lettore'],
]);
$estraneo->save();

/** Seduta con tutti presenti, aperta. */
$apri = static function (string $titolo, TipoOrgano $organo, int $quando, array $valori = []) use ($utenti): Seduta {
  $seduta = Seduta::create($valori + [
    'titolo' => ProvaPsiphos::titolo($titolo),
    'organo' => $organo->value,
    'data_seduta' => $quando,
    'data_convocazione' => $quando - 86400,
    'presidente' => $utenti[0]->id(),
    'segretario' => $utenti[1]->id(),
    'riferimento_regolamento' => "Art. 12-bis del Regolamento d'istituto",
  ]);
  $seduta->save();
  foreach ($utenti as $utente) {
    Presenza::create([
      'seduta' => $seduta->id(),
      'utente' => $utente->id(),
      'stato' => StatoPresenza::PRESENTE->value,
      'ingresso' => \Drupal::time()->getRequestTime(),
      'ultima_attivita' => \Drupal::time()->getRequestTime(),
    ])->save();
  }
  $seduta->transitaA(StatoSeduta::APERTA)->save();

  return $seduta;
};

/** Mette ai voti e chiude con tre favorevoli e un contrario. */
$vota = static function (Delibera $delibera) use ($urna, $scrutinio, $utenti): void {
  $delibera->transitaA(StatoDelibera::IN_VOTAZIONE)->save();
  foreach ([0, 1, 2] as $i) {
    $urna->deposita($delibera, $utenti[$i], [SchemaScheda::VOCE_FAVOREVOLE]);
  }
  $urna->deposita($delibera, $utenti[3], [SchemaScheda::VOCE_CONTRARIO]);
  $scrutinio->chiudiEScrutina($delibera);
};

$adesso = \Drupal::time()->getRequestTime();

echo "\n[1] La prassi dell'organo\n";
$collegio = $apri('Collegio di settembre', TipoOrgano::COLLEGIO_DOCENTI, $adesso - 7 * 86400);
EsitiApprovazione::verifica(
  'il Collegio, se la convocazione non dice altro, approva nella seduta successiva',
  $collegio->approvazioneNellaSuccessiva()
);
$consiglio = Seduta::create([
  'titolo' => ProvaPsiphos::titolo('Consiglio di classe'),
  'organo' => TipoOrgano::CONSIGLIO_CLASSE->value,
]);
EsitiApprovazione::verifica('un consiglio di classe approva seduta stante', !$consiglio->approvazioneNellaSuccessiva());
$consiglio->set('approvazione_verbale', 'successiva');
EsitiApprovazione::verifica('ma la convocazione può scegliere altrimenti', $consiglio->approvazioneNellaSuccessiva());

$punto = PuntoOdg::create(['seduta' => $collegio->id(), 'numero' => 1, 'oggetto' => 'Piano annuale delle attività']);
$punto->save();
$delibera = Delibera::create([
  'punto_odg' => $punto->id(),
  'numero_delibera' => '12',
  'quesito' => 'Si approva il piano annuale delle attività?',
  'tipo_voto' => TipoVoto::PALESE->value,
  'regola_maggioranza' => RegolaMaggioranza::MAGGIORANZA_VOTANTI->value,
  'dispositivo' => ['value' => 'Approva il piano annuale delle attività.', 'format' => 'plain_text'],
]);
$delibera->save();
$vota($delibera);
$collegio = $ricarica('psiphos_seduta', $collegio);
$collegio->transitaA(StatoSeduta::CHIUSA)->save();

$verbale = $verbalizzazione->perSeduta($collegio);
$verbale->set('testo', 'Il Presidente illustra il piano. Segue la discussione.')->save();

echo "\n[2] Il verbale si mette a disposizione, non si sigilla\n";
$sigillo = $verbalizzazione->sigillabile($verbale);
EsitiApprovazione::verifica('a seduta chiusa non si sigilla direttamente', !$sigillo['ammesso']);
EsitiApprovazione::verifica('e il motivo dice che va prima messo a disposizione', str_contains($sigillo['motivo'], 'messo a disposizione'));
EsitiApprovazione::verifica('si può invece mettere a disposizione', $verbalizzazione->mettibileInApprovazione($verbale)['ammesso']);
EsitiApprovazione::verifica(
  'finché è bozza, chi ha partecipato non lo legge',
  !$legge($verbale, $utenti[3])
);

$verbalizzazione->mettiInApprovazione($verbale, $utenti[1]);
$verbale = $ricarica('psiphos_verbale', $verbale);
$delibera = $ricarica('psiphos_delibera', $delibera);

EsitiApprovazione::verifica('messo a disposizione, il verbale è in lettura', $verbale->stato() === StatoVerbale::IN_APPROVAZIONE);
EsitiApprovazione::verifica('e non è sigillato', !$verbale->sigillato() && trim((string) $verbale->get('impronta_contenuto')->value) === '');
EsitiApprovazione::verifica('la seduta resta chiusa, non verbalizzata', $ricarica('psiphos_seduta', $collegio)->stato() === StatoSeduta::CHIUSA);
EsitiApprovazione::verifica(
  "l'estratto della delibera è già sigillato, con il suo documento",
  $delibera->attoSigillato() && $delibera->get('documento')->target_id !== NULL
);
$attoConservato = json_decode((string) $delibera->get('contenuto')->value, TRUE);
EsitiApprovazione::verifica(
  "e dichiara di venire dal verbale messo in lettura, con l'impronta di quel momento",
  ($attoConservato['verbale']['in_lettura'] ?? FALSE) === TRUE
    && $attoConservato['verbale']['impronta_contenuto'] === (string) $verbale->get('impronta_atti')->value
    && strlen((string) $verbale->get('impronta_atti')->value) === 64
);
EsitiApprovazione::verifica(
  'chi ha partecipato ora lo legge',
  $legge($verbale, $utenti[3])
);
EsitiApprovazione::verifica(
  'chi non era fra gli aventi diritto no',
  !$legge($verbale, $estraneo)
);
$resa = (string) \Drupal::service('renderer')->renderInIsolation(
  $gestoreEntita->getViewBuilder('psiphos_verbale')->view($verbale)
);
EsitiApprovazione::verifica('la pagina dice che è una bozza non ancora approvata', str_contains($resa, 'Bozza non ancora approvata'));
EsitiApprovazione::bloccata(
  'in lettura il testo non si può cambiare',
  static fn () => $ricarica('psiphos_verbale', $verbale)->set('testo', 'Testo ritoccato.')->save(),
  \LogicException::class
);

echo "\n[3] Riportato in bozza per una correzione\n";
$primoSigilloAtti = (int) $verbale->get('atti_sigillati_il')->value;
$primaImpronta = (string) $verbale->get('impronta_atti')->value;
EsitiApprovazione::verifica('il segretario lo può riportare in bozza', $verbalizzazione->riportabileInBozza($verbale)['ammesso']);
$verbalizzazione->riportaInBozza($verbale);
$verbale = $ricarica('psiphos_verbale', $verbale);
EsitiApprovazione::verifica('torna bozza', $verbale->stato() === StatoVerbale::BOZZA);
EsitiApprovazione::verifica('e chi ha partecipato non lo legge più', !$legge($verbale, $utenti[3]));
$verbale->set('testo', 'Il Presidente illustra il piano. Segue la discussione, con gli interventi dei proff. Rossi e Verdi.')->save();
$verbalizzazione->mettiInApprovazione($verbale, $utenti[1]);
$verbale = $ricarica('psiphos_verbale', $verbale);
EsitiApprovazione::verifica('corretto, torna in lettura', $verbale->inApprovazione());
EsitiApprovazione::verifica(
  "gli estratti restano quelli, e il loro riferimento al verbale non cambia",
  (int) $verbale->get('atti_sigillati_il')->value === $primoSigilloAtti
    && (string) $verbale->get('impronta_atti')->value === $primaImpronta
);
$verificaAtto = $costruttoreAtto->verifica($ricarica('psiphos_delibera', $delibera), $verbale);
EsitiApprovazione::verifica("e l'estratto continua a verificare", $verificaAtto['integro'] && $verificaAtto['corrispondente']);

echo "\n[4] La seduta successiva lo approva\n";
$successiva = Seduta::create([
  'titolo' => ProvaPsiphos::titolo('Collegio di ottobre'),
  'organo' => TipoOrgano::COLLEGIO_DOCENTI->value,
  'data_seduta' => $adesso,
  'data_convocazione' => $adesso - 86400,
  'presidente' => $utenti[0]->id(),
  'segretario' => $utenti[1]->id(),
  'riferimento_regolamento' => "Art. 12-bis del Regolamento d'istituto",
]);
$successiva->save();

$puntiSuccessiva = $gestoreEntita->getStorage('psiphos_punto_odg')->loadByProperties(['seduta' => $successiva->id()]);
$puntoApprovazione = reset($puntiSuccessiva);
$delibereApprovazione = $puntoApprovazione === FALSE ? [] : $gestoreEntita->getStorage('psiphos_delibera')->loadByProperties(['punto_odg' => $puntoApprovazione->id()]);
$approvazioneVerbale = reset($delibereApprovazione);
EsitiApprovazione::verifica(
  "alla convocazione del Collegio il punto di approvazione si aggiunge da sé, come primo",
  count($puntiSuccessiva) === 1 && (int) $puntoApprovazione->get('numero')->value === 1
    && str_contains((string) $puntoApprovazione->label(), 'approvazione del verbale')
);
EsitiApprovazione::verifica(
  'con la sua delibera, già legata al verbale e già compilata',
  $approvazioneVerbale instanceof Delibera
    && (int) $approvazioneVerbale->get('approva_verbale')->target_id === (int) $verbale->id()
    && trim((string) $approvazioneVerbale->get('dispositivo')->value) !== ''
    && $approvazioneVerbale->tipoVoto() === TipoVoto::PALESE
);
EsitiApprovazione::verifica('e il verbale non è più fra quelli da approvare', $approvazione->inAttesa($successiva) === []);

$altroConsiglio = Seduta::create([
  'titolo' => ProvaPsiphos::titolo('Consiglio di classe di ottobre'),
  'organo' => TipoOrgano::CONSIGLIO_CLASSE->value,
  'data_seduta' => $adesso,
  'presidente' => $utenti[0]->id(),
  'segretario' => $utenti[1]->id(),
  'riferimento_regolamento' => "Art. 12-bis del Regolamento d'istituto",
]);
$altroConsiglio->save();
EsitiApprovazione::verifica(
  "un altro organo non si vede proporre il verbale del Collegio",
  $gestoreEntita->getStorage('psiphos_punto_odg')->loadByProperties(['seduta' => $altroConsiglio->id()]) === []
    && $approvazione->inAttesa($altroConsiglio) === []
);

$successiva->transitaA(StatoSeduta::APERTA)->save();
foreach ($utenti as $utente) {
  Presenza::create([
    'seduta' => $successiva->id(),
    'utente' => $utente->id(),
    'stato' => StatoPresenza::PRESENTE->value,
    'ingresso' => $adesso,
    'ultima_attivita' => $adesso,
  ])->save();
}

$approvazioneVerbale->transitaA(StatoDelibera::IN_VOTAZIONE)->save();
EsitiApprovazione::verifica(
  "mentre si vota l'approvazione il verbale non si riporta in bozza",
  !$verbalizzazione->riportabileInBozza($ricarica('psiphos_verbale', $verbale))['ammesso']
);
foreach ([0, 1, 2] as $i) {
  $urna->deposita($approvazioneVerbale, $utenti[$i], [SchemaScheda::VOCE_FAVOREVOLE]);
}
$commutatore->switchTo($utenti[0]);
try {
  $scrutinio->chiudiEScrutina($approvazioneVerbale);
}
finally {
  $commutatore->switchBack();
}

$verbale = $ricarica('psiphos_verbale', $verbale);
EsitiApprovazione::verifica('approvata la delibera, il verbale si sigilla da solo', $verbale->sigillato());
EsitiApprovazione::verifica(
  'con il riferimento alla delibera che lo ha approvato',
  (int) $verbale->get('approvato_con')->target_id === (int) $approvazioneVerbale->id()
);
EsitiApprovazione::verifica('la seduta precedente è ora verbalizzata', $ricarica('psiphos_seduta', $collegio)->stato() === StatoSeduta::VERBALIZZATA);
$conservato = json_decode((string) $verbale->get('contenuto')->value, TRUE);
EsitiApprovazione::verifica(
  "il verbale conservato dice in quale seduta è stato approvato",
  ($conservato['approvazione']['seduta'] ?? '') === $successiva->uuid()
    && ($conservato['approvazione']['delibera'] ?? '') === $approvazioneVerbale->uuid()
);
EsitiApprovazione::verifica(
  'e ha il suo documento e la sua impronta',
  $verbale->get('documento')->target_id !== NULL && strlen((string) $verbale->get('impronta_contenuto')->value) === 64
);
$verificaVerbale = $costruttore->verifica($verbale);
EsitiApprovazione::verifica('il verbale sigillato verifica', $verificaVerbale['integro'] && $verificaVerbale['corrispondente']);
$verificaAtto = $costruttoreAtto->verifica($ricarica('psiphos_delibera', $delibera), $verbale);
EsitiApprovazione::verifica(
  "l'estratto sigillato prima dell'approvazione continua a verificare",
  $verificaAtto['integro'] && $verificaAtto['corrispondente']
);
EsitiApprovazione::verifica('sigillato, non si riporta più in bozza', !$verbalizzazione->riportabileInBozza($verbale)['ammesso']);

echo "\n[5] Non si vota l'approvazione di un testo che non è in lettura\n";
$terzo = $apri('Collegio di novembre', TipoOrgano::COLLEGIO_DOCENTI, $adesso + 86400);
$terzo = $ricarica('psiphos_seduta', $terzo);
$terzo->transitaA(StatoSeduta::CHIUSA)->save();
$verbaleInBozza = $verbalizzazione->perSeduta($terzo);
$quarto = $apri('Collegio di dicembre', TipoOrgano::COLLEGIO_DOCENTI, $adesso + 2 * 86400);
$puntoQuarto = PuntoOdg::create(['seduta' => $quarto->id(), 'numero' => 1, 'oggetto' => 'Approvazione del verbale']);
$puntoQuarto->save();
$approvazioneSenzaLettura = Delibera::create([
  'punto_odg' => $puntoQuarto->id(),
  'approva_verbale' => $verbaleInBozza->id(),
  'quesito' => 'Si approva il verbale?',
]);
$approvazioneSenzaLettura->save();
EsitiApprovazione::bloccata(
  "l'urna non si apre se il verbale è ancora una bozza",
  static fn () => $approvazioneSenzaLettura->transitaA(StatoDelibera::IN_VOTAZIONE),
  \LogicException::class
);

echo "\n[6] Seduta stante, come prima\n";
$stante = $apri('Consiglio seduta stante', TipoOrgano::CONSIGLIO_CLASSE, $adesso + 3 * 86400);
$stante = $ricarica('psiphos_seduta', $stante);
$stante->transitaA(StatoSeduta::CHIUSA)->save();
$verbaleStante = $verbalizzazione->perSeduta($stante);
EsitiApprovazione::verifica('a seduta chiusa si sigilla direttamente', $verbalizzazione->sigillabile($verbaleStante)['ammesso']);
EsitiApprovazione::verifica('e non si mette in lettura', !$verbalizzazione->mettibileInApprovazione($verbaleStante)['ammesso']);
$verbalizzazione->sigilla($verbaleStante, $utenti[1]);
$verbaleStante = $ricarica('psiphos_verbale', $verbaleStante);
EsitiApprovazione::verifica(
  'sigillato, senza alcuna traccia di approvazione',
  $verbaleStante->sigillato() && !array_key_exists('approvazione', json_decode((string) $verbaleStante->get('contenuto')->value, TRUE))
);

printf("\n--- %d superate, %d fallite ---\n", EsitiApprovazione::$superate, EsitiApprovazione::$fallite);

ProvaPsiphos::ripulisci();
echo "dati di prova rimossi\n";
