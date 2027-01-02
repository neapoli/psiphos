<?php

declare(strict_types=1);

namespace Drupal\psiphos\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\psiphos\Entity\Verbale;
use Drupal\psiphos\Service\ConservazioneDocumento;
use Drupal\psiphos\Service\Verbalizzazione;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Redazione del verbale e apposizione del sigillo.
 */
final class VerbaleForm extends ContentEntityForm {

  private Verbalizzazione $verbalizzazione;

  private ConservazioneDocumento $conservazione;

  public static function create(ContainerInterface $container): static {
    $istanza = parent::create($container);
    $istanza->verbalizzazione = $container->get('psiphos.verbalizzazione');
    $istanza->conservazione = $container->get('psiphos.conservazione_documento');

    return $istanza;
  }

  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $verbale = $this->entity;
    assert($verbale instanceof Verbale);

    $form['#cache']['max-age'] = 0;

    if ($verbale->sigillato()) {
      $form['sigillato'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['status' => [
          $this->t('Il verbale è sigillato e non è più modificabile. Per correggerlo occorre un verbale di rettifica, che lasci traccia di entrambi.'),
        ]],
        '#weight' => -100,
      ];
      $form['testo']['#disabled'] = TRUE;

      return $form;
    }

    $ammissibilita = $this->verbalizzazione->sigillabile($verbale);

    // In lettura il testo è bloccato: tutti devono leggere e approvare la
    // stessa versione. Lo si corregge riportandolo in bozza.
    if ($verbale->inApprovazione()) {
      $form['testo']['#disabled'] = TRUE;
      $messaggi = [
        $this->t("Il verbale è in lettura dal @quando: i componenti dell'organo lo possono leggere, e il testo non si può modificare. Si sigilla dopo l'approvazione nella seduta successiva. Gli estratti delle delibere sono già sigillati.", [
          '@quando' => \Drupal::service('date.formatter')->format((int) $verbale->get('in_approvazione_il')->value, 'custom', 'j F Y, H:i'),
        ]),
      ];
      if ($this->verbalizzazione->riportabileInBozza($verbale)['ammesso']) {
        $messaggi[] = $this->t('Se va corretto, riportalo in bozza: dopo la correzione lo rimetti a disposizione.');
      }
      $form['in_lettura'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['status' => $messaggi],
        '#weight' => -100,
      ];
      $form['anteprima'] = [
        '#type' => 'details',
        '#title' => $this->t('Il verbale come lo leggono i componenti'),
        '#weight' => 100,
        'contenuto' => $this->entityTypeManager->getViewBuilder('psiphos_verbale')->view($verbale),
      ];

      return $form;
    }

    $form['guida'] = [
      '#type' => 'item',
      '#weight' => -50,
      '#markup' => '<p>' . $this->t('Presenze, votazioni ed esiti sono già documentati automaticamente e comparirranno nel verbale: qui va riportato quanto non è deducibile dai dati, cioè la discussione e gli interventi.') . '</p>',
    ];

    if (!$this->conservazione->conservazioneDisponibile()) {
      $form['avvertenza_formato'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['warning' => [
          $this->t('Il formato di conservazione PDF/A non è producibile su questo server: il verbale sarà sigillato in PDF ordinario. Il formato effettivo resta registrato sul verbale, ma va segnalato al responsabile della conservazione.'),
        ]],
        '#weight' => -49,
      ];
    }

    $lettura = $this->verbalizzazione->mettibileInApprovazione($verbale);
    $seduta = $verbale->seduta();

    if ($seduta !== NULL && $seduta->approvazioneNellaSuccessiva()) {
      $form['approvazione'] = [
        '#type' => 'item',
        '#weight' => -47,
        '#markup' => '<p>' . $this->t("Questo verbale si approva nella seduta successiva. Finita la redazione, mettilo a disposizione: i componenti lo potranno leggere, il testo si bloccherà e gli estratti delle delibere saranno sigillati subito. Il verbale si sigilla da solo quando l'organo lo approva.") . '</p>',
      ];

      if (!$lettura['ammesso']) {
        $form['impedimento'] = [
          '#theme' => 'status_messages',
          '#message_list' => ['warning' => [$lettura['motivo']]],
          '#weight' => -48,
        ];
      }
    }
    elseif (!$ammissibilita['ammesso']) {
      $form['impedimento'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['warning' => [$ammissibilita['motivo']]],
        '#weight' => -48,
      ];
    }

    $form['anteprima'] = [
      '#type' => 'details',
      '#title' => $this->t('Anteprima del verbale'),
      '#weight' => 100,
      'contenuto' => $this->entityTypeManager->getViewBuilder('psiphos_verbale')->view($verbale),
    ];

    return $form;
  }

  protected function actions(array $form, FormStateInterface $form_state): array {
    $azioni = parent::actions($form, $form_state);
    $verbale = $this->entity;
    assert($verbale instanceof Verbale);

    if ($verbale->sigillato()) {
      return ['#type' => 'actions'];
    }

    if ($verbale->inApprovazione()) {
      $azioni = ['#type' => 'actions'];

      if ($this->verbalizzazione->riportabileInBozza($verbale)['ammesso']) {
        $azioni['riporta'] = [
          '#type' => 'submit',
          '#value' => $this->t('Riporta in bozza per correggerlo'),
          '#submit' => ['::riportaInBozza'],
          '#limit_validation_errors' => [],
          '#attributes' => [
            'data-psiphos-conferma' => $this->t('Riportare il verbale in bozza? I componenti non lo potranno più leggere finché non lo rimetti a disposizione.'),
          ],
        ];
      }

      // L'approvazione c'è ma il sigillo automatico non è riuscito.
      if ($this->verbalizzazione->sigillabile($verbale)['ammesso']) {
        $azioni['sigilla'] = [
          '#type' => 'submit',
          '#value' => $this->t('Sigilla il verbale approvato'),
          '#button_type' => 'primary',
          '#submit' => ['::sigillaApprovato'],
          '#limit_validation_errors' => [],
        ];
      }

      return $azioni;
    }

    $azioni['submit']['#value'] = $this->t('Salva la bozza');

    if ($this->verbalizzazione->mettibileInApprovazione($verbale)['ammesso']) {
      $azioni['lettura'] = [
        '#type' => 'submit',
        '#value' => $this->t("Metti a disposizione per l'approvazione"),
        '#button_type' => 'primary',
        '#submit' => ['::salvaEMettiInApprovazione'],
        '#attributes' => [
          'data-psiphos-conferma' => $this->t("Mettere il verbale a disposizione dei componenti? Il testo si bloccherà e gli estratti delle delibere saranno sigillati: da quel momento non saranno più modificabili."),
        ],
      ];
    }

    if ($this->verbalizzazione->sigillabile($verbale)['ammesso']) {
      $azioni['sigilla'] = [
        '#type' => 'submit',
        '#value' => $this->t('Sigilla il verbale'),
        '#button_type' => 'primary',
        '#submit' => ['::salvaESigilla'],
        '#attributes' => [
          'data-psiphos-conferma' => $this->t('Sigillare il verbale? Da questo momento non sarà più modificabile in alcuna parte.'),
        ],
      ];
    }

    return $azioni;
  }

  /**
   * Salva la bozza e appone il sigillo.
   */
  public function salvaESigilla(array $form, FormStateInterface $form_state): void {
    $verbale = $this->entity;
    assert($verbale instanceof Verbale);

    $verbale->save();

    try {
      $sigillato = $this->verbalizzazione->sigilla($verbale, $this->currentUser());
      $this->messenger()->addStatus($this->t('Verbale sigillato in formato @formato. La seduta è verbalizzata.', [
        '@formato' => $sigillato->get('formato')->value,
      ]));
      $form_state->setRedirectUrl($sigillato->toUrl());
    }
    catch (\Throwable $errore) {
      $this->messenger()->addError($this->t('Il verbale non è stato sigillato: @messaggio', [
        '@messaggio' => $errore->getMessage(),
      ]));
    }
  }

  /**
   * Salva la bozza e la mette a disposizione per l'approvazione.
   */
  public function salvaEMettiInApprovazione(array $form, FormStateInterface $form_state): void {
    $verbale = $this->entity;
    assert($verbale instanceof Verbale);

    $verbale->save();

    try {
      $this->verbalizzazione->mettiInApprovazione($verbale, $this->currentUser());
      $this->messenger()->addStatus($this->t("Verbale messo a disposizione: i componenti lo possono leggere. Gli estratti delle delibere sono sigillati. Il verbale si sigillerà con l'approvazione nella seduta successiva."));
    }
    catch (\Throwable $errore) {
      $this->messenger()->addError($this->t('Il verbale non è stato messo a disposizione: @messaggio', [
        '@messaggio' => $errore->getMessage(),
      ]));
    }

    $form_state->setRedirectUrl($verbale->toUrl('edit-form'));
  }

  /**
   * Riporta in bozza il verbale in lettura.
   */
  public function riportaInBozza(array $form, FormStateInterface $form_state): void {
    $verbale = $this->entityTypeManager->getStorage('psiphos_verbale')->loadUnchanged($this->entity->id());
    assert($verbale instanceof Verbale);

    try {
      $this->verbalizzazione->riportaInBozza($verbale);
      $this->messenger()->addStatus($this->t('Verbale riportato in bozza. Dopo la correzione rimettilo a disposizione dei componenti.'));
    }
    catch (\Throwable $errore) {
      $this->messenger()->addError($errore->getMessage());
    }

    $form_state->setRedirectUrl($verbale->toUrl('edit-form'));
  }

  /**
   * Sigilla il verbale già approvato, quando il sigillo automatico è mancato.
   */
  public function sigillaApprovato(array $form, FormStateInterface $form_state): void {
    $verbale = $this->entityTypeManager->getStorage('psiphos_verbale')->loadUnchanged($this->entity->id());
    assert($verbale instanceof Verbale);

    try {
      $sigillato = $this->verbalizzazione->sigilla($verbale, $this->currentUser());
      $this->messenger()->addStatus($this->t('Verbale sigillato. La seduta è verbalizzata.'));
      $form_state->setRedirectUrl($sigillato->toUrl());
    }
    catch (\Throwable $errore) {
      $this->messenger()->addError($this->t('Il verbale non è stato sigillato: @messaggio', [
        '@messaggio' => $errore->getMessage(),
      ]));
    }
  }

  public function save(array $form, FormStateInterface $form_state): int {
    $esito = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Bozza del verbale salvata.'));
    $form_state->setRedirectUrl($this->entity->toUrl('edit-form'));

    return $esito;
  }

}
