<?php

declare(strict_types=1);

namespace Drupal\psiphos\Service;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\psiphos\Entity\Delibera;
use Drupal\psiphos\Entity\PuntoOdg;
use Drupal\psiphos\Entity\SedutaInterface;
use Drupal\psiphos\Entity\Verbale;
use Drupal\psiphos\Enum\RegolaMaggioranza;
use Drupal\psiphos\Enum\SchemaScheda;
use Drupal\psiphos\Enum\StatoDelibera;
use Drupal\psiphos\Enum\StatoVerbale;
use Drupal\psiphos\Enum\TipoOrgano;
use Drupal\psiphos\Enum\TipoVoto;

/**
 * Approvazione, nella seduta successiva, del verbale di una seduta.
 *
 * Il Collegio dei docenti apre di regola la seduta con la lettura e
 * l'approvazione del verbale della precedente. Psíphos la propone: alla
 * convocazione di un Collegio aggiunge il punto da solo, per gli altri
 * organi lo si aggiunge dalla pagina della seduta, scegliendo il verbale.
 * Fra i consigli di classe l'organo è lo stesso per tipo ma non per classe,
 * e indovinare quale verbale approvare sarebbe un errore.
 */
final class ApprovazioneVerbali {

  public function __construct(
    private readonly EntityTypeManagerInterface $gestoreEntita,
    private readonly DateFormatterInterface $formatoData,
  ) {}

  /**
   * Verbali in lettura che la seduta può approvare.
   *
   * Sono quelli delle sedute precedenti dello stesso tipo di organo, non
   * ancora approvati e senza un'approvazione già in corso altrove.
   *
   * @return array<int, \Drupal\psiphos\Entity\Verbale>
   */
  public function inAttesa(SedutaInterface $seduta): array {
    $archivioVerbali = $this->gestoreEntita->getStorage('psiphos_verbale');
    $identificativi = $archivioVerbali->getQuery()
      ->accessCheck(FALSE)
      ->condition('stato', StatoVerbale::IN_APPROVAZIONE->value)
      ->notExists('approvato_con')
      ->condition('seduta.entity:psiphos_seduta.organo', $seduta->organo()->value)
      ->condition('seduta.entity:psiphos_seduta.data_seduta', (int) $seduta->get('data_seduta')->value, '<')
      ->sort('seduta.entity:psiphos_seduta.data_seduta')
      ->execute();

    $verbali = [];
    foreach ($archivioVerbali->loadMultiple($identificativi) as $verbale) {
      if (!$verbale instanceof Verbale || (int) $verbale->get('seduta')->target_id === (int) $seduta->id()) {
        continue;
      }
      if ($this->approvazioneGiaPredisposta($verbale, $seduta)) {
        continue;
      }
      $verbali[] = $verbale;
    }

    return $verbali;
  }

  /**
   * Vero se un'approvazione del verbale è già in corso o già in questa seduta.
   */
  private function approvazioneGiaPredisposta(Verbale $verbale, SedutaInterface $seduta): bool {
    $archivio = $this->gestoreEntita->getStorage('psiphos_delibera');
    $identificativi = $archivio->getQuery()
      ->accessCheck(FALSE)
      ->condition('approva_verbale', $verbale->id())
      ->execute();

    foreach ($archivio->loadMultiple($identificativi) as $delibera) {
      assert($delibera instanceof Delibera);
      $stato = $delibera->stato();

      if ($stato === StatoDelibera::ANNULLATA) {
        continue;
      }
      if ((int) $delibera->get('seduta')->target_id === (int) $seduta->id()) {
        return TRUE;
      }
      if (!$stato->definitivo()) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Alla convocazione di un Collegio, propone l'approvazione dei verbali.
   *
   * @return array<int, \Drupal\psiphos\Entity\PuntoOdg>
   *   I punti aggiunti.
   */
  public function proponiAllaConvocazione(SedutaInterface $seduta): array {
    if ($seduta->organo() !== TipoOrgano::COLLEGIO_DOCENTI) {
      return [];
    }

    $punti = [];
    foreach ($this->inAttesa($seduta) as $verbale) {
      $punti[] = $this->aggiungi($seduta, $verbale);
    }

    return $punti;
  }

  /**
   * Aggiunge alla seduta il punto e la delibera di approvazione del verbale.
   *
   * Alla convocazione l'ordine del giorno è vuoto e il punto è il primo,
   * come si usa. Aggiunto dopo, va in coda: rinumerare da soli i punti già
   * scritti cambierebbe numeri che la convocazione ha già comunicato.
   */
  public function aggiungi(SedutaInterface $seduta, Verbale $verbale): PuntoOdg {
    $precedente = $verbale->seduta();
    $quando = $precedente === NULL
      ? ''
      : $this->formatoData->format((int) $precedente->get('data_seduta')->value, 'custom', 'j F Y');
    $numeroPrecedente = $precedente === NULL ? '' : trim((string) $precedente->get('numero')->value);

    $riferimento = $numeroPrecedente === ''
      ? (string) t('della seduta del @quando', ['@quando' => $quando])
      : (string) t('della seduta n. @numero del @quando', ['@numero' => $numeroPrecedente, '@quando' => $quando]);

    $punto = PuntoOdg::create([
      'seduta' => $seduta->id(),
      'numero' => $this->numeroDelPunto($seduta),
      'oggetto' => (string) t('Lettura e approvazione del verbale @riferimento', ['@riferimento' => $riferimento]),
      'deliberativo' => TRUE,
    ]);
    $punto->save();

    Delibera::create([
      'punto_odg' => $punto->id(),
      'approva_verbale' => $verbale->id(),
      'quesito' => (string) t('Si approva il verbale @riferimento?', ['@riferimento' => $riferimento]),
      'oggetto' => (string) t('Approvazione del verbale @riferimento', ['@riferimento' => $riferimento]),
      'dispositivo' => [
        'value' => (string) t('di approvare il verbale @riferimento, messo a disposizione dei componenti prima della seduta.', ['@riferimento' => $riferimento]),
        'format' => 'plain_text',
      ],
      'tipo_voto' => TipoVoto::PALESE->value,
      'schema_scheda' => SchemaScheda::APPROVAZIONE->value,
      'regola_maggioranza' => RegolaMaggioranza::MAGGIORANZA_VOTANTI->value,
    ])->save();

    return $punto;
  }

  private function numeroDelPunto(SedutaInterface $seduta): int {
    $archivio = $this->gestoreEntita->getStorage('psiphos_punto_odg');
    $identificativi = $archivio->getQuery()
      ->accessCheck(FALSE)
      ->condition('seduta', $seduta->id())
      ->execute();

    $usati = [];
    foreach ($archivio->loadMultiple($identificativi) as $punto) {
      $usati[] = (int) $punto->get('numero')->value;
    }

    if ($usati === []) {
      return 1;
    }

    return max($usati) + 1;
  }

}
