<?php

declare(strict_types=1);

namespace Drupal\psiphos\Plugin\Validation\Constraint;

use Drupal\psiphos\Entity\Seduta;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Verifica il vincolo CoperturaRegolamento.
 */
class CoperturaRegolamentoValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $seduta, Constraint $vincolo): void {
    if (!$seduta instanceof Seduta || $seduta->inPresenza()) {
      return;
    }

    if (trim((string) $seduta->get('riferimento_regolamento')->value) !== '') {
      return;
    }

    /** @var \Drupal\psiphos\Plugin\Validation\Constraint\CoperturaRegolamento $vincolo */
    $this->context->buildViolation($vincolo->messaggio)
      ->atPath('riferimento_regolamento')
      ->addViolation();
  }

}
