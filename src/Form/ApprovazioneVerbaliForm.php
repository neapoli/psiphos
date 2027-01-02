<?php

declare(strict_types=1);

namespace Drupal\psiphos\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\psiphos\Entity\SedutaInterface;
use Drupal\psiphos\Entity\Verbale;
use Drupal\psiphos\Enum\StatoSeduta;
use Drupal\psiphos\Service\ApprovazioneVerbali;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sceglie i verbali precedenti da approvare nella seduta.
 */
final class ApprovazioneVerbaliForm extends FormBase {

  private ApprovazioneVerbali $approvazione;

  public static function create(ContainerInterface $container): static {
    $istanza = new static();
    $istanza->approvazione = $container->get('psiphos.approvazione_verbali');

    return $istanza;
  }

  public function getFormId(): string {
    return 'psiphos_approvazione_verbali';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?SedutaInterface $psiphos_seduta = NULL): array {
    $form_state->set('seduta', $psiphos_seduta);

    if ($psiphos_seduta === NULL || $psiphos_seduta->stato() !== StatoSeduta::CONVOCATA) {
      $form['nota'] = [
        '#markup' => '<p>' . $this->t("L'ordine del giorno si compone prima che la seduta si apra.") . '</p>',
      ];

      return $form;
    }

    $opzioni = [];
    foreach ($this->approvazione->inAttesa($psiphos_seduta) as $verbale) {
      $seduta = $verbale->seduta();
      $opzioni[$verbale->id()] = $seduta === NULL
        ? $verbale->label()
        : $this->t('@titolo, del @quando', [
          '@titolo' => $seduta->label(),
          '@quando' => \Drupal::service('date.formatter')->format((int) $seduta->get('data_seduta')->value, 'custom', 'j F Y'),
        ]);
    }

    if ($opzioni === []) {
      $form['nota'] = [
        '#markup' => '<p>' . $this->t("Nessun verbale di @organo è in lettura in attesa di approvazione.", [
          '@organo' => mb_strtolower($psiphos_seduta->organo()->etichetta()),
        ]) . '</p>',
      ];

      return $form;
    }

    $form['verbali'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Verbali da approvare in questa seduta'),
      '#description' => $this->t("Sono i verbali delle sedute precedenti di @organo messi a disposizione dei componenti. Per ciascuno si aggiunge in coda all'ordine del giorno un punto con la sua delibera di approvazione, già compilata: approvata la delibera, il verbale si sigilla.", [
        '@organo' => mb_strtolower($psiphos_seduta->organo()->etichetta()),
      ]),
      '#options' => $opzioni,
      '#required' => TRUE,
    ];

    $form['azioni'] = ['#type' => 'actions'];
    $form['azioni']['invia'] = [
      '#type' => 'submit',
      '#value' => $this->t("Aggiungi all'ordine del giorno"),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $seduta = $form_state->get('seduta');
    assert($seduta instanceof SedutaInterface);

    $scelti = array_filter($form_state->getValue('verbali') ?? []);
    $disponibili = [];
    foreach ($this->approvazione->inAttesa($seduta) as $verbale) {
      $disponibili[(int) $verbale->id()] = $verbale;
    }

    $aggiunti = 0;
    foreach ($scelti as $identificativo) {
      $verbale = $disponibili[(int) $identificativo] ?? NULL;
      if ($verbale instanceof Verbale) {
        $this->approvazione->aggiungi($seduta, $verbale);
        $aggiunti++;
      }
    }

    $this->messenger()->addStatus($this->formatPlural($aggiunti,
      "Aggiunto all'ordine del giorno il punto di approvazione del verbale.",
      "Aggiunti all'ordine del giorno @count punti di approvazione dei verbali."
    ));
    $form_state->setRedirectUrl($seduta->toUrl());
  }

}
