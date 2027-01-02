<?php

declare(strict_types=1);

namespace Drupal\psiphos\Enum;

/**
 * Stato di redazione del verbale.
 *
 * Il §7 dell'allegato tecnico chiede documenti «immodificabili, completi e
 * associati ai metadati necessari a garantirne autenticità, integrità e
 * contestualizzazione». La bozza esiste perché la redazione è un'attività
 * umana che richiede tempo; il sigillo è il momento in cui il documento
 * smette di essere modificabile e diventa un atto.
 *
 * Fra i due può stare l'approvazione. Il Collegio dei docenti approva di
 * regola il verbale nella seduta successiva: finita la redazione, il
 * segretario lo mette a disposizione, i componenti lo leggono, e il sigillo
 * arriva solo quando l'organo lo ha approvato. Nel frattempo il testo è
 * bloccato, perché tutti leggano e approvino la stessa versione.
 */
enum StatoVerbale: string {

  case BOZZA = 'bozza';
  case IN_APPROVAZIONE = 'in_approvazione';
  case SIGILLATO = 'sigillato';

  public function etichetta(): string {
    return match ($this) {
      self::BOZZA => (string) t('Bozza in redazione'),
      self::IN_APPROVAZIONE => (string) t("In lettura, in attesa di approvazione"),
      self::SIGILLATO => (string) t('Sigillato'),
    };
  }

  public function modificabile(): bool {
    return $this === self::BOZZA;
  }

  /**
   * Vero se chi ha partecipato alla seduta può leggerlo.
   */
  public function consultabile(): bool {
    return $this !== self::BOZZA;
  }

  /**
   * @return array<string, string>
   */
  public static function opzioni(): array {
    $opzioni = [];
    foreach (self::cases() as $caso) {
      $opzioni[$caso->value] = $caso->etichetta();
    }
    return $opzioni;
  }

}
