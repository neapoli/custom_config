<?php

namespace Drupal\custom_config_valutazione\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Impostazioni del riquadro di valutazione e di Web Analytics Italia.
 */
class ImpostazioniForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'custom_config_valutazione_impostazioni';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['custom_config_valutazione.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('custom_config_valutazione.settings');
    $form['attiva'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Riquadro di valutazione nelle pagine di contenuto'),
      '#description' => $this->t('«Quanto sono chiare le informazioni su questa pagina?», da 1 a 5 stelle e motivi, in fondo alle pagine pubblicate e a quelle di Amministrazione Trasparente (esclusa la home). I risultati per anno sono pubblicati in «Servizi in rete» (D.Lgs. 82/2005, art. 7, c. 3).'),
      '#default_value' => (bool) $config->get('attiva'),
    ];
    $form['wai'] = ['#type' => 'details', '#title' => $this->t('Web Analytics Italia'), '#open' => TRUE];
    $form['wai']['wai_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('ID del sito'),
      '#description' => $this->t('Numero assegnato da Web Analytics Italia dopo la registrazione del sito su webanalytics.italia.it. Se vuoto, lo script non viene inserito. Senza cookie e solo per i visitatori non autenticati. L\'indirizzo pubblico delle statistiche si indica nelle impostazioni di Amministrazione Trasparente («Servizi in rete»).'),
      '#default_value' => $config->get('wai_id'),
      '#size' => 10,
      '#maxlength' => 10,
    ];
    $form['wai']['wai_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Indirizzo del tracker'),
      '#default_value' => $config->get('wai_url'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $id = trim((string) $form_state->getValue('wai_id'));
    if ($id !== '' && !ctype_digit($id)) {
      $form_state->setErrorByName('wai_id', $this->t('L\'ID del sito è un numero.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('custom_config_valutazione.settings')
      ->set('attiva', (bool) $form_state->getValue('attiva'))
      ->set('wai_id', trim((string) $form_state->getValue('wai_id')))
      ->set('wai_url', trim((string) $form_state->getValue('wai_url')))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
