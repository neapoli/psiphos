<?php

declare(strict_types=1);

namespace Drupal\psiphos\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;

/**
 * Una seduta a distanza o mista indica l'articolo del Regolamento (§8).
 *
 * Il §8 dell'allegato tecnico chiede che il Regolamento d'istituto disciplini
 * lo svolgimento a distanza, e senza quella copertura la deliberazione è
 * impugnabile: convocare una seduta senza indicare l'articolo che la
 * legittima è il difetto che si scopre dopo, quando qualcuno impugna. Una
 * seduta interamente in presenza si tiene nella forma ordinaria e non ne ha
 * bisogno.
 *
 * @Constraint(
 *   id = "PsiphosCoperturaRegolamento",
 *   label = @Translation("Copertura regolamentare delle sedute a distanza"),
 *   type = "entity:psiphos_seduta"
 * )
 */
class CoperturaRegolamento extends Constraint {

  /**
   * Messaggio per la seduta a distanza o mista priva del riferimento.
   *
   * @var string
   */
  public string $messaggio = "Indica l'articolo del Regolamento d'istituto che disciplina le sedute a distanza: per una seduta a distanza o mista il §8 dell'allegato tecnico lo richiede. Non serve solo se la seduta si tiene interamente in presenza.";

}
