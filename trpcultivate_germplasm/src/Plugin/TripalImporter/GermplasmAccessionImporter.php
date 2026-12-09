<?php

namespace Drupal\trpcultivate_germplasm\Plugin\TripalImporter;

use Drupal\Core\Entity\EntityTypeManager;
use Drupal\Core\Render\Renderer;
use Drupal\tripal_chado\TripalImporter\ChadoImporterBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Messenger\Messenger;
use Drupal\tripal\Services\TripalFileRetriever;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager;
use Drupal\tripal\TripalImporter\Attribute\TripalImporter;
use Drupal\tripal_chado\ChadoBuddy\PluginManagers\ChadoBuddyPluginManager;
use Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoOrganismBuddy;
use Drupal\trpcultivate\Plugin\Validators\ValidDataFile;
use Drupal\trpcultivate\Plugin\Validators\EmptyCell;
use Drupal\trpcultivate\Plugin\Validators\ValidDelimitedFile;
use Drupal\trpcultivate\Plugin\Validators\ValidHeaders;
use Drupal\trpcultivate\Plugin\Validators\ValidOrganism;
use Drupal\trpcultivate\Service\TripalCultivateFileTemplateService;
use Drupal\trpcultivate\Service\ImportValidationHelper;
use Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager;

/**
 * Tripal Importer plugin for importing germplasm accessions into Chado.
 */
#[TripalImporter(
   id: 'trpcultivate-germplasm-accession',
   label: new TranslatableMarkup('Tripal Cultivate: Germplasm Accessions'),
   description: new TranslatableMarkup('Imports germplasm accessions into Chado with metadata meeting BrAPI standards.'),
   file_types: ['tsv', 'txt'],
   use_analysis: FALSE,
   require_analysis: FALSE,
   upload_title: new TranslatableMarkup('Germplasm Accession Import'),
   button_text: new TranslatableMarkup('Import Germplasm Accessions'),
   file_upload: TRUE,
   file_local: TRUE,
   file_remote: TRUE,
   file_required: TRUE,
   cardinality: 1
 )]
class GermplasmAccessionImporter extends ChadoImporterBase {

  use StringTranslationTrait;

  /**
   * Headers required by this importer.
   *
   * @var array
   *
   * The following keys are required:
   * - 'name': The column header name as it should appear in the input file.
   * - 'description': A user-friendly description of the header that will be
   *   displayed to the user through the form.
   * - 'type': one of "required" or "optional" to indicate whether the column
   *   needs to have values present or not.
   *
   * NOTE: Order MUST reflect the desired order of headers in the input file.
   */
  protected array $headers = [
    [
      'name' => 'Germplasm Name',
      'description' => 'Name of this germplasm accession (e.g. CDC Redberry)',
      'type' => 'required',
    ],
    [
      'name' => 'External Database',
      'description' => 'The institution who assigned the accession. (e.g. KnowPulse Germplasm)',
      'type' => 'required',
    ],
    [
      'name' => 'Accession Number',
      'description' => 'A unique identifier for the accession (e.g. KP:GERM58)',
      'type' => 'required',
    ],
    [
      'name' => 'Scientific Name',
      'description' => 'The full scientific name of the germplasm accession (e.g. "Lens culinaris" or "Pisum sativum var. medullare")',
      'type' => 'required',
    ],
    [
      'name' => 'Institute Code',
      'description' => 'The code for the Institute that bred the material (e.g. CUAC)',
      'type' => 'optional',
    ],
    [
      'name' => 'Institute Name',
      'description' => 'The name of the Institute that bred the material (e.g. "Crop Development Center, University of Saskatchewan")',
      'type' => 'optional',
    ],
    [
      'name' => 'Country of Origin Code',
      'description' => '3-letter ISO 3166-1 code of the country in which the sample was originally sourced (e.g. 124)',
      'type' => 'optional',
    ],
    [
      'name' => 'Biological Status of Accession',
      'description' => 'The 3 digit code representing the biological status of the accession (e.g. 410)',
      'type' => 'optional',
    ],
    [
      'name' => 'Breeding Method',
      'description' => 'The unique identifier for the breeding method used to create this germplasm (e.g. "Recurrent selection")',
      'type' => 'optional',
    ],
    [
      'name' => 'Pedigree',
      'description' => 'The cross name and optional selection history (e.g. 1049F^3/819-5R)',
      'type' => 'optional',
    ],
    [
      'name' => 'Synonyms',
      'description' => 'Any synonyms of the accession, separated by a comma. (e.g. Redberry)',
      'type' => 'optional',
    ],
  ];

  /**
   * A Database query interface for querying Chado using Tripal DBX.
   *
   * @var Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * Used to track whether an error is logged during the import process.
   *
   * If it is set to TRUE, then the db transaction will not be committed.
   *
   * @var bool
   */
  protected $error_tracker = FALSE;

  /**
   * The service for retreiving configuration values.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $config_factory;

  /**
   * The Chado Buddy service manager.
   *
   * @var Drupal\tripal_chado\ChadoBuddy\PluginManagers\ChadoBuddyPluginManager
   */
  protected ChadoBuddyPluginManager $buddy_manager;

  /**
   * An instance of the organism Chado Buddy.
   *
   * @var Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoOrganismBuddy
   */
  protected ChadoOrganismBuddy $organism_buddy;

  /**
   * The TripalCultivate validator plugin manager.
   *
   * @var \Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager
   */
  protected TripalCultivateValidatorManager $service_validatorPluginManager;

  /**
   * The Drupal Renderer.
   *
   * @var \Drupal\Core\Render\Renderer
   */
  protected Renderer $service_Renderer;

  /**
   * The TripalCultivate File Template Service.
   *
   * @var \Drupal\trpcultivate\Service\TripalCultivateFileTemplateService
   */
  protected TripalCultivateFileTemplateService $service_FileTemplate;

  /**
   * The Entity Type Manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManager
   */
  protected EntityTypeManager $service_entityTypeManager;

  /**
   * The Drupal Messenger Service.
   *
   * @var \Drupal\Core\Messenger\Messenger
   */
  protected Messenger $service_Messenger;

  /**
   * Used to reference the validation result summary in the form.
   *
   * @var string
   */
  protected string $validation_result = 'validation_result';

  /**
   * Expected column settings.
   *
   * @var array
   */
  protected array $expected_columns;

  /**
   * An associative array of cvterms as the key and the cvterm_id as the value.
   *
   * @var array
   */
  protected $cvterms = [
    'accession' => NULL,
    'subtaxa' => NULL,
    'institute_code' => NULL,
    'institute_name' => NULL,
    'country_of_origin_code' => NULL,
    'biological_status_of_accession_code' => NULL,
    'breeding_method_DbId' => NULL,
    'pedigree' => NULL,
    'synonym' => NULL,
    'stock_relationship_type_synonym' => NULL,
  ];

  /**
   * Implements ContainerFactoryPluginInterface->create().
   *
   * OVERRIDES create() from the parent, ChadoImporterBase.php, in order to
   * introduce the config factory.
   *
   * Since we have implemented the ContainerFactoryPluginInterface this static
   * function will be called behind the scenes when a Plugin Manager uses
   * createInstance(). Specifically this method is used to determine the
   * parameters to pass to the constructor.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array $configuration
   *   An associative array of configuration information about the plugin
   *   instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   *
   * @return static
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tripal_chado.database'),
      $container->get('tripal_chado.chado_buddy'),
      $container->get('plugin.manager.trpcultivate_validator'),
      $container->get('config.factory'),
      $container->get('trpcultivate.template_generator'),
      $container->get('entity_type.manager'),
      $container->get('renderer'),
      $container->get('messenger'),
      $container->get('tripal.logger'),
      $container->get('tripal.fileretriever'),
      $container->get('tripal.backend_publish'),
    );
  }

  /**
   * Implements __construct().
   *
   * OVERRIDES __construct() from the parent, ChadoImporterBase.php, in order
   * to introduce the config factory.
   *
   * Since we have implemented the ContainerFactoryPluginInterface, the
   * constructor will be passed additional parameters added by the create()
   * function. This allows our plugin to use dependency injection without our
   * plugin manager service needing to worry about it.
   *
   * @param array $configuration
   *   An associative array of configuration information about the plugin.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   The Chado database connection service.
   * @param Drupal\tripal_chado\ChadoBuddy\PluginManagers\ChadoBuddyPluginManager $buddy_manager
   *   The ChadoBuddy plugin manager.
   * @param Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager $service_validatorPluginManager
   *   The TripalCultivate validator plugin manager.
   * @param Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory service.
   * @param Drupal\trpcultivate\Service\TripalCultivateFileTemplateService $service_FileTemplate
   *   The service used to generate the termplate file.
   *   The service used to generate the termplate file.
   * @param Drupal\Core\Entity\EntityTypeManager $service_entityTypeManager
   *   The entity type manager.
   * @param Drupal\Core\Render\Renderer $renderer
   *   The Drupal renderer service.
   * @param Drupal\Core\Messenger\Messenger $messenger
   *   The messenger service.
   * @param Drupal\tripal\Services\TripalLogger $logger
   *   The tripal logger service.
   * @param Drupal\tripal\Services\TripalFileRetriever $fileretriever
   *   The tripal file retriever service.
   * @param Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager $publish_manager
   *   The tripal backend publish manager service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    ChadoConnection $chado_connection,
    ChadoBuddyPluginManager $buddy_manager,
    TripalCultivateValidatorManager $service_validatorPluginManager,
    ConfigFactoryInterface $config_factory,
    TripalCultivateFileTemplateService $service_FileTemplate,
    EntityTypeManager $service_entityTypeManager,
    Renderer $renderer,
    Messenger $messenger,
    TripalLogger $logger,
    TripalFileRetriever $fileretriever,
    TripalBackendPublishManager $publish_manager,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $chado_connection,
      $messenger,
      $logger,
      $fileretriever,
      $publish_manager,
    );
    $this->chado_connection = $chado_connection;
    $this->config_factory = $config_factory;
    $this->buddy_manager = $buddy_manager;
    $this->service_validatorPluginManager = $service_validatorPluginManager;
    $this->organism_buddy = $this->buddy_manager->createInstance('chado_organism_buddy', []);
    $this->service_entityTypeManager = $service_entityTypeManager;
    $this->service_FileTemplate = $service_FileTemplate;
    $this->service_Renderer = $renderer;
    $this->service_Messenger = $messenger;
  }

  /**
   * Set a cvterm with its cvterm_id.
   *
   * @param string $key
   *   A key used in the config settings.yml.
   * @param int $cvterm_id
   *   The cvterm ID.
   *
   * @return true
   *   Always returns TRUE.
   */
  public function setCvterm($key, $cvterm_id) {
    $this->cvterms[$key] = $cvterm_id;
    return TRUE;
  }

  /**
   * Get a cvterm ID, given a key that maps to the config settings.yml.
   *
   * @param string $key
   *   The cvterm name.
   *
   * @return int
   *   The cvterm ID.
   */
  public function getCvterm($key) {
    return $this->cvterms[$key];
  }

  /**
   * Configure all the validators this importer uses.
   *
   * @param array $form_values
   *   An array of the importer form values provided to formValidate.
   * @param string $file_mime_type
   *   A string of the MIME type of the input file, usually grabbed from the
   *   file object using $file->getMimeType()
   *
   * @return array
   *   A listing of configured validator objects first keyed by their inputType.
   *   More specifically:
   *   - [inputType]: and array of validator instances. Not an
   *     associative array although the keys do indicate what
   *     order they should be run in.
   */
  public function configureValidators(array $form_values, string $file_mime_type) {
    $validators = [];

    // Make the header columns into a simplified array for easy reference:
    // - Keyed by the column header name.
    // - Values are the column header's position in the $headers property (ie.
    //   its index if we assume no keys were assigned).
    $header_index = [];
    $headers = $this->headers;
    foreach ($headers as $i => $column_details) {
      $header_index[$column_details['name']] = $i;
    }

    // -----------------------------------------------------
    // File level
    // - File exists and is the expected type
    $instance = $this->service_validatorPluginManager->createInstance('valid_data_file');
    // Set supported mime-types using the valid file extensions (file_types) as
    // defined in the annotation for this importer on line 25.
    $supported_file_extensions = $this->plugin_definition['file_types'];
    $instance->setSupportedMimeTypes($supported_file_extensions);
    $validators['file']['valid_data_file'] = $instance;

    // -----------------------------------------------------
    // Raw row level
    // - File rows are properly delimited
    $instance = $this->service_validatorPluginManager->createInstance('valid_delimited_file');
    // Configure the number of columns in a single row for this validator. We
    // will count the columns that are type 'required' and set that as a strict
    // number of columns.
    $required_column_count = count(array_filter($this->headers, function ($h) {
      return $h['type'] == 'required';
    }));
    $instance->setExpectedColumns($required_column_count, FALSE);
    $this->expected_columns = $instance->getExpectedColumns();
    // Set the MIME type of this input file.
    $instance->setFileMimeType($file_mime_type);
    $validators['raw-row']['valid_delimited_file'] = $instance;

    // -----------------------------------------------------
    // Header Level
    // - All column headers match expected header format
    $instance = $this->service_validatorPluginManager->createInstance('valid_headers');
    // Use our $headers property to configure what we expect for a header in the
    // input file.
    $instance->setHeaders($this->headers);
    // Configure the minimum expected number of columns. Any additional columns
    // will be ignored.
    $num_columns = count($this->headers);
    $instance->setExpectedColumns($num_columns, FALSE);
    $validators['header-row']['valid_header'] = $instance;

    // -----------------------------------------------------
    // Data Row Level
    // - All data row cells in columns 0-3 are not empty
    $instance = $this->service_validatorPluginManager->createInstance('empty_cell');
    $indices = [
      $header_index['Germplasm Name'],
      $header_index['External Database'],
      $header_index['Accession Number'],
      $header_index['Scientific Name'],
    ];
    $instance->setIndices($indices);
    $validators['data-row']['empty_cell'] = $instance;

    // - Organism exists in the database.
    $instance = $this->service_validatorPluginManager->createInstance('valid_organism');
    $indices = [
      $header_index['Scientific Name'],
    ];
    $instance->setInputType('data-row');
    $instance->setIndices($indices);
    $validators['data-row']['valid_organism'] = $instance;

    return $validators;
  }

  /**
   * {@inheritDoc}
   */
  public function form($form, &$form_state) {
    $form = parent::form($form, $form_state);

    $form['#attached']['library'][] = 'trpcultivate/describe-header-window';

    // Validation result.
    $storage = $form_state->getStorage();

    // Full validation result summary.
    if (isset($storage[$this->validation_result])) {
      $validation_result = $storage[$this->validation_result];

      $form['validation_result'] = [
        '#type' => 'inline_template',
        '#theme' => 'validation_result_window',
        '#data' => [
          'validation_result' => $validation_result,
        ],
        '#weight' => -100,
      ];
    }

    // Select the entire genus field and make sure it is sorted and distinct.
    $genus_query = $this->chado_connection->select('1:organism', 'o')
      ->fields('o', ['genus'])
      ->orderBy('genus')
      ->distinct();
    $genus = $genus_query->execute()->fetchAllKeyed(0, 0);

    // If there is only one genus, it should be the default.
    $default_genus = '';
    if ($genus && count($genus) == 1) {
      $default_genus = array_keys($genus)[0];
    }

    $form['instructions'] = [
      '#weight' => -99,
      '#markup' => '
        <h2>Import Germplasm Accessions</h2>
        <p>Use this form to import germplasm accessions into Chado with metadata that meet the BrAPI standards. <b>Please confirm the file format and column order before upload as this will insert records into your Chado database.</b> </p>
      ',
    ];

    $form['genus'] = [
      '#weight' => -80,
      '#type' => 'select',
      '#title' => $this->t('Genus'),
      '#options' => $genus,
      '#default_value' => $default_genus,
      '#empty_value' => '',
      '#empty_option' => '- Select -',
      '#required' => TRUE,
      '#description' => $this->t('Select the genus of the germplasm accessions in your file. If your file consists of multiple genus, it is best practice to separate it into one file per genus and upload each one individually.'),
    ];

    // This importer does not support using file sources from existing field.
    // #access: (bool) Whether the element is accessible or not; when FALSE,
    // the element is not rendered and the user submitted value is not taken
    // into consideration.
    $form['file']['file_upload_existing']['#access'] = FALSE;

    return $form;
  }

  /**
   * {@inheritDoc}
   *
   * @see TripalImporter::formValidate()
   */
  public function formValidate($form, &$form_state) {
    $form_values = $form_state->getValues();

    $header_index = [];
    $headers = $this->headers;
    foreach ($headers as $i => $column_details) {
      $header_index[$column_details['name']] = $i;
    }

    $file_id = $form_values['file_upload'];

    // Load our file object.
    $file = $this->service_entityTypeManager->getStorage('file')->load($file_id);

    // Get the mime type which is used to validate the file and split the rows.
    $file_mime_type = $file->getMimeType();

    // Configure the validators.
    $validators = $this->configureValidators($form_values, $file_mime_type);

    // A FLAG to keep track if any validator fails.
    // We will only continue to the next input-type if all validators of the
    // current input-type pass.
    $failed_validator = FALSE;

    // Keep track of failed items. This is a nested array keyed as follows:
    // - The unique name of a validator instance, which maps to the second level
    //   of the $validators array.
    //   - For row-level input-type validators, this is further keyed by the
    //     row number that the failure for this validator instance occurred.
    // The value (level 1 for non row-level validators, level 2 for row-level
    // validators) is the validation results array returned by the validator.
    $failures = [];

    // Check if any previous validators failed before moving on to the next
    // input-type validation.
    if ($failed_validator === FALSE) {
      // **********************************************************************
      // File Validation
      // **********************************************************************
      foreach ($validators['file'] as $validator_name => $validator) {
        // Set failures for this validator name to an empty array to signal that
        // this validator has been run.
        $failures[$validator_name] = [];
        $result = $validator->validateFile($file_id);

        // Check if validation failed and save the results if it did.
        if (array_key_exists('valid', $result) && $result['valid'] === FALSE) {
          $failed_validator = TRUE;
          $failures[$validator_name] = $result;
        }
      }
    }

    // Check if any previous validators failed before moving on to the next
    // input-type validation.
    if ($failed_validator === FALSE) {

      // Open and read file in this uri.
      $file_uri = $file->getFileUri();
      $handle = fopen($file_uri, 'r');

      // Line counter.
      $line_no = 0;

      // Begin column and row validation.
      while (!feof($handle)) {
        // This variable will indicate if the validator has failed. It is set to
        // FALSE for every row to indicate that the line is valid to start with,
        // then execute the tests below to prove otherwise.
        $row_has_failed = FALSE;

        // Current row.
        $line = fgets($handle);
        $line_no++;
        // Skip this line if its empty, but line numbers should remain accurate.
        if (empty(trim($line))) {
          continue;
        }

        // ********************************************************************
        // Raw Row Validation
        // ********************************************************************
        foreach ($validators['raw-row'] as $validator_name => $validator) {
          // Set failures for this validator name to an empty array to signal
          // that this validator has been run.
          if (!array_key_exists($validator_name, $failures)) {
            $failures[$validator_name] = [];
          }

          $result = $validator->validateRawRow($line);

          // Check if validation failed and save the results if it did.
          if (array_key_exists('valid', $result) && $result['valid'] === FALSE) {
            $row_has_failed = TRUE;
            $failures[$validator_name][$line_no] = $result;
          }
        }

        // If any raw-row validators failed, skip further validation and move
        // on to the next row in the data file.
        if ($row_has_failed === TRUE) {
          $failed_validator = TRUE;
          continue;
        }

        // ********************************************************************
        // Header Row Validation
        // ********************************************************************
        if ($line_no == 1) {
          // Split line into an array of values.
          $header_row = ImportValidationHelper::splitRowIntoColumns($line, $file_mime_type);

          foreach ($validators['header-row'] as $validator_name => $validator) {
            // Set failures for this validator name to an empty array to signal
            // that this validator has been run.
            if (!array_key_exists($validator_name, $failures)) {
              $failures[$validator_name] = [];
            }

            $result = $validator->validateRow($header_row);

            // Check if validation failed and save the results if it did.
            if (array_key_exists('valid', $result) && $result['valid'] === FALSE) {
              $row_has_failed = TRUE;
              $failures[$validator_name] = $result;
            }
          }

          // If any header-row validators failed, skip validation of the data
          // rows.
          if ($row_has_failed === TRUE) {
            $failed_validator = TRUE;
            break;
          }
        }

        // ********************************************************************
        // Data Row Validation
        // ********************************************************************
        elseif ($line_no > 1) {
          // Split line into an array using the delimiter supported by this
          // importer when it was configured.
          $data_row = ImportValidationHelper::splitRowIntoColumns($line, $file_mime_type);

          // Call each validator on this row of the file.
          foreach ($validators['data-row'] as $validator_name => $validator) {
            // Set failures for this validator name to an empty array to signal
            // that this validator has been run, but ONLY if it doesn't exist.
            // (ie. this validator may have already failed on a previous row, so
            // we don't want to overwrite previous validation failures.)
            if (!array_key_exists($validator_name, $failures)) {
              $failures[$validator_name] = [];
            }
            $result = $validator->validateRow($data_row);
            // Check if validation failed.
            if (array_key_exists('valid', $result) && $result['valid'] === FALSE) {
              $row_has_failed = TRUE;
              $failed_validator = TRUE;
              $failures[$validator_name][$line_no] = $result;
            }
          }
        }
      }
      // Close the file.
      fclose($handle);
    }

    $validation_feedback = $this->processValidationMessages($failures);

    // Save all validation results in Drupal storage to create a summary report.
    $storage = $form_state->getStorage();
    $storage[$this->validation_result] = $validation_feedback;
    $form_state->setStorage($storage);

    // Check if the $validation_feedback contains 'fail' or 'todo' status.
    // If either is found, prevent form submission.
    $submit_form = TRUE;

    foreach ($validation_feedback as $feedback_item) {
      if ($feedback_item['status'] == 'todo' || $feedback_item['status'] == 'fail') {
        $submit_form = FALSE;

        // No need to inspect other validators, a single instance of fail/todo
        // is sufficient to prevent form submission.
        break;
      }
    }

    if ($submit_form === FALSE) {
      // Provide a general error message indicating that input values and/or the
      // data file may contain one or more errors.
      $this->service_Messenger
        ->addError($this->t('Your file import was not successful. Please check the Validation Result Window for errors and try again.'));

      // Prevent this form from submitting and reload form with all the
      // validation failures in the storage system.
      $form_state->setRebuild(TRUE);
    }
  }

  /**
   * Configures and processes validation messages for the user.
   *
   * @param array $failures
   *   An array containing the return values from any failed validators. If
   *   validation was run for a validator instance, this is keyed by the unique
   *   name assigned to each validator-input type combination. This key will
   *   only contain values IF validation failed at any point that it was run. It
   *   is further keyed by row number IF the validator failed on that row as a
   *   row-level validator.
   *   Specifically:
   *   - [VALIDATOR INSTANCE NAME]
   *     - [ROW NUMBER (only if row-level validator)]
   *       - 'case': a developer-focused string describing the case checked.
   *       - 'valid': FALSE to indicate that validation failed.
   *       - 'failedItems': an array of items that failed. Structure of this
   *         array is dependent on the validator.
   *
   * @return array
   *   An array of feedback to provide to the user. It summarizes the validation
   *   results reported by the validators in formValidate (i.e. $failures). This
   *   array is keyed by a validation line, which is a string that is associated
   *   with a line in the validate UI dispalyed to the user. Specifically:
   *   - [VALIDATION LINE]:
   *     - 'title': A user-focused message describing the validation that took
   *       place.
   *     - 'status': One of: 'todo', 'pass', 'fail'.
   *     - 'details': A render array that will display details of any failures
   *       to guide the user to fix problems with their input file. The type of
   *       render array depends on the validator, but the most common types are
   *       item list and table.
   */
  public function processValidationMessages(array $failures) {
    // Array to hold all the user feedback. Currently this includes an entry for
    // each validator. However, in future designs we may combine more then one
    // validator into a single line in the validate UI and, thus, a single entry
    // in this array. Everything is set to status of 'todo' to start and will
    // only change to one of 'pass' or 'fail' if the $failures[] array is
    // defined for that validator, indicating that validation did take place.
    $messages = [
      // ------------------------------- FILE ----------------------------------
      'valid_data_file' => [
        'title' => 'File is valid and not empty',
        'status' => 'todo',
        'details' => '',
      ],
      // ----------------------------- RAW ROW ---------------------------------
      'valid_delimited_file' => [
        'title' => 'Lines are properly delimited',
        'status' => 'todo',
        'details' => '',
      ],
      // ---------------------------- HEADER ROW -------------------------------
      'valid_header' => [
        'title' => 'File has all of the column headers expected',
        'status' => 'todo',
        'details' => '',
      ],
      // ----------------------------- DATA ROW --------------------------------
      'empty_cell' => [
        'title' => 'Required cells contain a value',
        'status' => 'todo',
        'details' => '',
      ],
      'valid_organism' => [
        'title' => 'Organism(s) exist(s) in the database',
        'status' => 'todo',
        'details' => '',
      ],
    ];
    $header_names = array_column($this->headers, 'name');

    // A flag to indicate whether any data row level validation can be set to
    // pass or remains as 'todo' if there are no failures at that stage. This is
    // because we don't want to mislead the user to think all data rows pass
    // validation if there are raw rows that failed, since they haven't been
    // looked at yet by data row validators.
    $raw_row_failed = FALSE;

    // ---------------------- Process Validation Results -----------------------
    // For each validator:
    // 1. Check if $failures[$validator_name] exists, which indicates it was
    // run. If it was not run, then do nothing since it has already been marked
    // as "todo" in the $messages array.
    // 2. Check if $failures[$validator_name] is empty, which indicates that
    // validation passed and there are no errors to report for this validator.
    // 3. Otherwise, process failures for this validator with a dedicated method
    // that will build a render array of the feedback for the user.
    // -------------------------------------------------------------------------
    // Valid Data File.
    $validator_name = 'valid_data_file';
    if (array_key_exists($validator_name, $failures)) {
      if (!empty($failures[$validator_name])) {
        $messages[$validator_name]['status'] = 'fail';
        $messages[$validator_name]['details'] = ValidDataFile::processItemWithSimpleList($failures[$validator_name]);
      }
      else {
        $messages[$validator_name]['status'] = 'pass';
      }
    }

    // Valid Delimited File.
    $validator_name = 'valid_delimited_file';
    if (array_key_exists($validator_name, $failures)) {
      if (!empty($failures[$validator_name])) {
        // Set this flag so that data row-level validation doesn't pass.
        $raw_row_failed = TRUE;
        $messages[$validator_name]['status'] = 'fail';

        $metadata = [
          'strict_flag' => $this->expected_columns['strict'],
          'number_of_columns' => $this->expected_columns['number_of_columns'],
        ];
        $messages[$validator_name]['details'] = ValidDelimitedFile::processListWithDescribedTable($failures[$validator_name], $metadata);
      }
      else {
        $messages[$validator_name]['status'] = 'pass';
      }
    }

    // Valid Headers.
    $validator_name = 'valid_header';
    if (array_key_exists($validator_name, $failures)) {
      if (!empty($failures[$validator_name])) {
        $messages[$validator_name]['status'] = 'fail';

        $metadata = [
          'column_headers' => $header_names,
        ];
        $messages[$validator_name]['details'] = ValidHeaders::processListWithDescribedTable($failures[$validator_name], $metadata);
      }
      else {
        $messages[$validator_name]['status'] = 'pass';
      }
    }

    // Empty Cell.
    $validator_name = 'empty_cell';
    if (array_key_exists($validator_name, $failures)) {
      if (!empty($failures[$validator_name])) {
        $messages[$validator_name]['status'] = 'fail';

        $metadata = [
          'column_headers' => $header_names,
        ];
        $messages[$validator_name]['details'] = EmptyCell::processListWithDescribedTable($failures[$validator_name], $metadata);
      }
      // Only pass if raw row validation didn't fail.
      elseif (!$raw_row_failed) {
        $messages[$validator_name]['status'] = 'pass';
      }
      // Otherwise, leave status as 'todo' since 1+ raw rows failed.
    }

    // Valid Organism.
    $validator_name = 'valid_organism';
    if (array_key_exists($validator_name, $failures)) {
      if (!empty($failures[$validator_name])) {
        $messages[$validator_name]['status'] = 'fail';
        $metadata = [
          'input_type' => 'data-row',
          'column_headers' => [
            3 => 'Scientific Name',
          ],
        ];
        $messages[$validator_name]['details'] = ValidOrganism::processListWithDescribedTable($failures[$validator_name], $metadata);
      }
      else {
        $messages[$validator_name]['status'] = 'pass';
      }
    }

    return $messages;
  }

  /**
   * Checks if our terms have been set already from the config file.
   *
   * This is helpful for automated test functionality where terms are
   * set there using our setCvterm() function.
   * If not already set, then the value of the term is set using setCvterm()
   * here.
   */
  public function setUpCvterms() {

    $germplasm_config = $this->config_factory->get('trpcultivate_germplasm.settings');
    // Iterate through our cvterms
    // If it hasn't been set before, set it now.
    foreach ($this->cvterms as $term => $value) {
      if (!isset($value)) {
        $terms_string = 'terms.' . $term;
        $this->setCvterm($term, $germplasm_config->get($terms_string));
      }
    }
  }

  /**
   * {@inheritDoc}
   *
   * @see TripalImporter::run()
   */
  public function run() {

    // Check if the stock_synonym table exists before moving forward.
    if (!$this->chado_connection->schema()->tableExists('stock_synonym')) {
      throw new \Exception(
        "Could not find stock_synonym table in the current database schema."
      );
    }

    // Grabbing our arguments from the form.
    $arguments = $this->getArguments();

    // The path to the uploaded file is always made available using the
    // 'files' argument. The importer can support multiple files, therefore
    // this is an array of files, where each has a 'file_path' key specifying
    // where the file is located on the server.
    $file_path = $arguments['files'][0]['file_path'];
    if (!file_exists($file_path)) {
      throw new \Exception(
        "File does not exist: $file_path"
      );
    }

    // Grab the genus name.
    $genus_name = $arguments['run_args']['genus'];

    // Make sure our CVterms are all set.
    $this->setUpCvterms();

    // Set up the ability to track progress so we can report it to the user.
    $filesize = filesize($file_path);
    $this->setTotalItems($filesize);
    $this->setItemsHandled(0);
    $bytes_read = 0;
    $line_count = 0;

    // Open the file and start iterating through each line.
    $germplasm_file = fopen($file_path, 'r');
    if (!$germplasm_file) {
      throw new \Exception(
        "Could not open file: $file_path"
      );
    }

    while (!feof($germplasm_file)) {
      $current_line = fgets($germplasm_file);
      $line_count++;

      // Calculate how many bytes we have read from the file and let the
      // importer know how many have been processed so it can provide a
      // progress indicator.
      $bytes_read += mb_strlen($current_line);
      $this->setItemsHandled($bytes_read);

      // Check for empty lines, comment lines and a header line.
      $current_line = trim($current_line);
      if ($current_line == '') {
        continue;
      }
      if (preg_match('/^#/', $current_line)) {
        continue;
      }
      if (preg_match('/^Germplasm/i', $current_line)) {
        continue;
      }

      // Split our columns into an array for easier processing.
      $germplasm_columns = explode("\t", $current_line);
      $num_columns = count($germplasm_columns);
      if ($num_columns < 4) {
        $this->logger->error("Insufficient number of columns detected (<4) for line # @line", ['@line' => $line_count]);
        $this->error_tracker = TRUE;
        // Continue to next line since we already know this will cascade into
        // further errors.
        continue;
      }

      // Collect our values from our current line into variables
      // Since the 1st 4 columns are required, make sure there are values there.
      for ($i = 0; $i < 4; $i++) {
        $column = $i + 1;
        if ($germplasm_columns[$i] == '') {
          $this->logger->error("Column @column is required and cannot be empty for line # @line", [
            '@column' => $column,
            '@line' => $line_count,
          ]);
          $this->error_tracker = TRUE;
          // Continue to next line since we already know this will cascade into
          // further errors.
          continue 2;
        }
      }
      $germplasm_name = $germplasm_columns[0];
      $external_database = $germplasm_columns[1];
      $accession_number = $germplasm_columns[2];
      $scientific_name = $germplasm_columns[3];
      $stock_properties = [
        'institute_code' => $germplasm_columns[4] ?? '',
        'institute_name' => $germplasm_columns[5] ?? '',
        'country_of_origin_code' => $germplasm_columns[6] ?? '',
        'biological_status_of_accession_code' => $germplasm_columns[7] ?? '',
        'breeding_method_DbId' => $germplasm_columns[8] ?? '',
        'pedigree' => $germplasm_columns[9] ?? '',
      ];
      $synonyms = $germplasm_columns[10] ?? '';

      $genus_from_file = explode(' ', $scientific_name)[0];
      if ($genus_from_file != $genus_name) {
        $this->logger->error("The genus \"@genus_from_file\" from the scientific name \"@scientific_name\" does not match the selected genus \"@genus_name\".", [
          '@genus_from_file' => $genus_from_file,
          '@scientific_name' => $scientific_name,
          '@genus_name' => $genus_name,
        ]);
        $this->error_tracker = TRUE;
        // Continue to next line since we already know this will cascade into
        // further errors.
        continue;
      }

      // Here we are calling 5 separate functions to check for and insert
      // various parts of the input file. Everything is wrapped in a try-catch
      // to ensure a useful error message can be passed onto the user and that
      // all errors that the file encounters can be reported at one time and
      // not committed to the database.
      try {
        // STEP 1: Pull out the organism ID for the current germplasm.
        $organism_id = $this->getOrganismId($scientific_name);

        // STEP 2: Check/Insert this germplasm into the Chado stock table.
        if ($organism_id) {
          $stock_id = $this->getStockId($germplasm_name, $accession_number, $organism_id);
        }

        if (isset($stock_id) && ($stock_id != NULL)) {
          // STEP 3: Load the external database info into Chado dbxref table.
          $this->getDbxrefId($external_database, $stock_id, $accession_number);

          // STEP 4: Load stock properties.
          $this->loadStockProperties($stock_id, $stock_properties);

          // STEP 5: Load synonyms.
          $this->loadSynonyms($stock_id, $synonyms, $organism_id);
        }
      }
      catch (\Exception $e) {
        $this->logger->error("An unusual error occurred when processing germplasm \"@germplasm\". Here is the stack trace: \n" . $e->getMessage() . "\n", ['@germplasm' => $germplasm_name]);
        $this->error_tracker = TRUE;
      }
    }
    // Check the error flag.
    // If true, throw an exception explaining that nothing will be added to the
    // database unless errors are resolved.
    if ($this->error_tracker) {
      throw new \Exception(
        "The database transaction was not commited due to the presence of one or more errors. Please fix all errors and try the import again."
      );
    }
    else {
      $this->logger->notice("Reached end of file without encountering any errors. Transaction will be committed to the database.");
    }
  }

  /**
   * Checks if an organism exists in Chado and returns the primary key.
   *
   * Otherwise throws an error if the organism does not exist or there
   * are multiple matches.
   *
   * @param string $scientific_name
   *   The scientific name of the organism.
   *
   * @return int|false
   *   The value of the primary key for the organism record in Chado.
   *   If no single primary key can be retrieved, then FALSE is returned.
   */
  public function getOrganismId($scientific_name) {
    $organism_array = $this->organism_buddy->getOrganismFromScientificName($scientific_name);

    if (!$organism_array) {
      $this->logger->error("Could not find an organism \"@organism_name\" in the database.", ['@organism_name' => $scientific_name]);
      $this->error_tracker = TRUE;
      return FALSE;
    }
    // We also want to check if we were given only one value back, as there is
    // potential to retrieve multiple organism IDs.
    if (is_array($organism_array) && (count($organism_array) > 1)) {
      $this->logger->error("Found more than one organism ID for \"@organism_name\" when only 1 was expected.", ['@organism_name' => $scientific_name]);
      $this->error_tracker = TRUE;
      return FALSE;
    }

    return $organism_array[0]->getValue('organism.organism_id');
  }

  /**
   * Checks if a stock exists in Chado.
   *
   * If the stock does not exist, insert it and returns the primary
   * key in the stock table. If the stock already exists, logs an error.
   *
   * @param string $germplasm_name
   *   The name of the germplasm.
   * @param string $accession_number
   *   A unique identifier for the germplasm accession.
   * @param int $organism_id
   *   The primary key of the stock's organism in the organism table.
   *
   * @return int|false
   *   The value of the primary key for the stock record in Chado. If the stock
   *   already exists and does not match the accession number or type, or it
   *   cannot be inserted, then FALSE is returned.
   */
  public function getStockId($germplasm_name, $accession_number, $organism_id) {

    $accession_type_id = $this->getCvterm('accession');

    // First query the stock table:
    // 1. Using a regular condition to ensure the organism_id is a match
    // 2. Create an OR condition group to look for records that match germplasm
    //    name OR the uniquename. Since the unique constraint is
    //    organism_id/uniquename/type_id, we have to make sure this combo
    //    doesn't already exist with a different germplasm name.
    $query = $this->chado_connection->select('1:stock', 's')
      ->fields('s', ['stock_id', 'name', 'uniquename', 'type_id'])
      ->condition('s.organism_id', $organism_id, '=');

    $orGroup = $query->orConditionGroup()
      ->condition('s.name', $germplasm_name, '=')
      ->condition('s.uniquename', $accession_number, '=');

    // Now add the OR condition group to the query.
    $query->condition($orGroup);
    $record = $query->execute()->fetchAll();

    // We may have retrieved 1+ records that share the germplasm name and/or 1+
    // records that share the accession_number. In this case, throw an error
    // since there's no way to enter a new record with a unique
    // organism_id/uniquename/type_id combo in this scenario.
    if (count($record) >= 2) {
      $stock_string_array = [];
      foreach ($record as $stock_hit) {
        $stock_string = $stock_hit->name . " (uniquename=" . $stock_hit->uniquename . "; stock_id=" . $stock_hit->stock_id . ")";
        array_push($stock_string_array, $stock_string);
      }

      $this->logger->error("Found more than one stock ID for \"@germplasm_name\" and/or \"@accession\". The existing stocks are: @stock_list", [
        '@germplasm_name' => $germplasm_name,
        '@accession' => $accession_number,
        '@stock_list' => implode(", ", $stock_string_array),
      ]);
      $this->error_tracker = TRUE;
      return FALSE;
    }

    elseif (count($record) == 1) {
      // Handle the situation where a stock record exists.
      // Here we are individually checking that our uniquename, name and type_id
      // all match what is in the input file. This is to provide an informative
      // error message if one of these don't match. In the future, we may want
      // to handle each case differently.
      // For example, some groups may want to allow the same germplasm name but
      // a different type_id to be allowed.
      // 1. Check the uniquename matches the accession_number column in file.
      if ($accession_number != $record[0]->uniquename) {
        $this->logger->error("A stock already exists for \"@germplasm_name\" but with an accession of \"@accession\" which does not match the input file.", [
          '@germplasm_name' => $germplasm_name,
          '@accession' => $record[0]->uniquename,
        ]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
      // 2. Check that our germplasm name matches
      if ($germplasm_name != $record[0]->name) {
        $this->logger->error("A stock already exists for accession \"@accession\" but with a germplasm name of \"@germplasm_name\" which does not match the input file.", [
          '@germplasm_name' => $record[0]->name,
          '@accession' => $accession_number,
        ]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
      // 3. Check the type_id is of type accession
      if ($accession_type_id != $record[0]->type_id) {
        $this->logger->error("A stock already exists for \"@germplasm_name\" but with a type ID of \"@type\" which is not of type \"accession\".", [
          '@germplasm_name' => $germplasm_name,
          '@type' => $accession_type_id,
        ]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
      // Confirmed that the selected record matches what's in the upload file,
      // so return the stock_id.
      return $record[0]->stock_id;
    }
    // Confirmed that a stock record doesn't yet exist, so now we create one.
    else {
      $values = [
        'organism_id' => $organism_id,
        'name' => $germplasm_name,
        'uniquename' => $accession_number,
        'type_id' => $accession_type_id,
      ];

      $this->logger->notice("Inserting \"@germplasm_name\".", ['@germplasm_name' => $germplasm_name]);

      $result = $this->chado_connection->insert('1:stock')
        ->fields($values)
        ->execute();

      // If the primary key is available, then the insert worked and we can
      // return it.
      if ($result) {
        return $result;
      }
      else {
        $this->logger->error("Insertion of \"@germplasm_name\" failed.", ['@germplasm_name' => $germplasm_name]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
    }
  }

  /**
   * Checks if a dbxref exists in Chado and if not, inserts it.
   *
   * Then, updates the stock table to include the dbxref_id. Returns the primary
   * key in the dbxref table.
   *
   * @param string $external_database
   *   The name of the institution who assigned the accession.
   * @param int $stock_id
   *   The value of the primary key for the stock record in Chado.
   * @param string $accession_number
   *   A unique identifier for the germplasm accession.
   *
   * @return int|false
   *   The value of the primary key for the dbxref record in Chado.
   */
  public function getDbxrefId($external_database, $stock_id, $accession_number) {
    // -------------------------------------------------
    // Check if the external database exists in chado.db
    // If not, report an error
    // -------------------------------------------------
    $db_query = $this->chado_connection->select('1:db', 'db')
      ->fields('db', ['db_id']);
    $db_query->condition('db.name', $external_database, '=');
    $db_record = $db_query->execute()->fetchAll();

    if (count($db_record) >= 2) {
      $this->logger->error("Found more than one db ID for \"@external_db\".", ['@external_db' => $external_database]);
      $this->error_tracker = TRUE;
      return FALSE;
    }

    elseif (count($db_record) == 0) {
      $this->logger->error("Unable to find \"@external_db\" in chado.db.", ['@external_db' => $external_database]);
      $this->error_tracker = TRUE;
      return FALSE;
    }

    // Confirmed that a single record of this external database exists.
    $db_id = $db_record[0]->db_id;

    // -------------------------------------------------
    // Check if the dbxref for this stock already exists
    // If not, insert it
    // -------------------------------------------------
    $dbx_query = $this->chado_connection->select('1:dbxref', 'dbx')
      ->fields('dbx', ['dbxref_id']);
    $dbx_query->condition('dbx.accession', $accession_number, '=')
      ->condition('dbx.db_id', $db_id, '=');
    $dbx_record = $dbx_query->execute()->fetchAll();

    if (count($dbx_record) >= 2) {
      $this->logger->error("Found more than one dbxref ID for \"@accession\".", ['@accession' => $accession_number]);
      $this->error_tracker = TRUE;
      return FALSE;
    }
    elseif (count($dbx_record) == 1) {
      $dbxref_id = $dbx_record[0]->dbxref_id;
    }
    // Couldn't find the dbxref_id for this accession, so insert it.
    else {
      $values = [
        'db_id' => $db_id,
        'accession' => $accession_number,
      ];
      $result = $this->chado_connection->insert('1:dbxref')
        ->fields($values)
        ->execute();

      // If the primary key is not available, then the insert failed.
      if (!$result) {
        $this->logger->error("Insertion of \"@accession\" into chado.dbxref failed.", ['@accession' => $accession_number]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
      else {
        $dbxref_id = $result;
      }
    }

    // ------------------------------------------------------------------------
    // Update the stock table to include the dbxref_id
    // After making sure a different one doesn't already exist (throw an error)
    // ------------------------------------------------------------------------
    $stock_query = $this->chado_connection->select('1:stock', 's')
      ->fields('s', ['dbxref_id']);
    $stock_query->condition('s.stock_id', $stock_id, '=');
    $stock_record = $stock_query->execute()->fetchAll();

    if ($stock_record[0]->dbxref_id == "") {
      $update_stock = $this->chado_connection->update('1:stock')
        ->fields(['dbxref_id' => $dbxref_id])
        ->condition('stock_id', $stock_id, '=')
        ->execute();

      // Since update queries return the number of rows affected, check that
      // only one row was changed.
      if ($update_stock != 1) {
        $this->logger->error("An attempt to update the dbxref_id of \"@stock\" reported that \"@number\" rows were affected.", [
          '@stock' => $accession_number,
          '@number' => $update_stock,
        ]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
      else {
        return $dbxref_id;
      }
    }
    // Otherwise, the correct dbxref_id might already be set,
    // so we're good to go.
    elseif ($stock_record[0]->dbxref_id == $dbxref_id) {
      return $dbxref_id;
    }
    // OR, it is something entirely different - so report an error.
    else {
      $this->logger->error("There is already a primary dbxref_id for stock ID \"@stock\" that does not match the external database and accession provided in the file (@external_db:@accession).", [
        '@stock' => $stock_id,
        '@external_db' => $external_database,
        '@accession' => $accession_number,
      ]);
      $this->error_tracker = TRUE;
      return FALSE;
    }

  }

  /**
   * Checks each property within an array and inserts them into chado.stockprop.
   *
   * Returns true if the insert was successful.
   *
   * @param int $stock_id
   *   The value of the primary key for the stock record in Chado.
   * @param array $stock_properties
   *   An array of optional properties to be attached to a stock.
   *
   * @return bool
   *   Returns true if inserting all the properties was successful,
   *   including if there are no properties
   */
  public function loadStockProperties($stock_id, $stock_properties) {

    foreach ($stock_properties as $property => $prop_value) {

      // Skip if the value of this property is empty.
      if (($prop_value !== '0') && empty($prop_value)) {
        continue;
      }
      // Lookup the CV term.
      $cvterm_id = $this->getCvterm($property);
      if ($cvterm_id) {
        // Try to lookup the stockprop_id in Chado.
        $stockprop_query = $this->chado_connection->select('1:stockprop', 'sp')
          ->fields('sp', ['stockprop_id', 'value', 'rank'])
          ->condition('sp.stock_id', $stock_id, '=')
          ->condition('sp.type_id', $cvterm_id, '=');
        $stockprop_record = $stockprop_query->execute()->fetchAll();
        // If one or more record(s) exists for this stock, check if one is the
        // same as in the file. If not, then add it but increase the rank by 1.
        if (count($stockprop_record) >= 1) {
          $maxrank = 0;
          foreach ($stockprop_record as $record) {
            $found = FALSE;
            if ($record->value == $prop_value) {
              $found = TRUE;
              break;
            }
            else {
              $rank = $record->rank;
              if ($rank > $maxrank) {
                $maxrank = $rank;
              }
            }
          }
          if ($found == FALSE) {
            // Insert this property into the stockprop table and increment the
            // max rank by one.
            $values = [
              'stock_id' => $stock_id,
              'type_id' => $cvterm_id,
              'value' => $prop_value,
              'rank' => ++$maxrank,
            ];
            $result = $this->chado_connection->insert('1:stockprop')
              ->fields($values)
              ->execute();

            // If the primary key is not available, then the insert failed.
            if (!$result) {
              $this->logger->error("Insertion of stock property \"@property\" into chado.stockprop failed.", ['@property' => $property]);
              $this->error_tracker = TRUE;
              return FALSE;
            }
          }
        }

        // If no records exist, then insert the property as normal.
        else {
          $values = [
            'stock_id' => $stock_id,
            'type_id' => $cvterm_id,
            'value' => $prop_value,
          ];
          $result = $this->chado_connection->insert('1:stockprop')
            ->fields($values)
            ->execute();

          // If the primary key is not available, then the insert failed.
          if (!$result) {
            $this->logger->error("Insertion of stock property \"@property\" into chado.stockprop failed.", ['@property' => $property]);
            $this->error_tracker = TRUE;
            return FALSE;
          }
        }
      }
      else {
        $this->logger->error("Unable to retrieve the cvterm_id of property \"@property\"", ['@property' => $property]);
        $this->error_tracker = TRUE;
        return FALSE;
      }
    }
  }

  /**
   * Loads each synonym into the chado.synonym and chado.stock_synonym tables.
   *
   * Returns true if the insert was successful.
   *
   * @param int $stock_id
   *   The value of the primary key for the stock record in Chado.
   * @param string $synonyms
   *   The name that is a synonym of the current germplasm. Multiple
   *   synonyms may be specified, in which case they are expected to
   *   be separated using a comma or semicolon.
   * @param int $organism_id
   *   The primary key of the stock's organism in the organism table.
   *
   * @return bool
   *   Returns true if inserting all the properties was successful,
   *   including if there are no properties
   */
  public function loadSynonyms($stock_id, $synonyms, $organism_id) {

    if ($synonyms) {
      // Separate out multiple synonyms if we have them by either
      // semicolons or commas. Whitespace is optional.
      $all_synonyms = preg_split("/[;,]\s*/", $synonyms);

      foreach ($all_synonyms as $synonym) {
        $synonym = trim($synonym);
        $synonym_type_id = $this->getCvterm('synonym');

        // Check for and load any synonyms to chado.synonym.
        $synonym_query = $this->chado_connection->select('1:synonym', 's')
          ->fields('s', ['synonym_id'])
          ->condition('s.name', $synonym, '=')
          ->condition('s.type_id', $synonym_type_id, '=');
        $synonym_ids = $synonym_query->execute()->fetchCol();

        // Make sure there aren't 2 or more records for this synonym.
        if (count($synonym_ids) >= 2) {
          $this->logger->error("Found more than one synonym for \"@synonym\" in chado.synonym (synonym_ids @ids).", [
            '@synonym' => $synonym,
            '@ids' => implode(', ', $synonym_ids),
          ]);
          $this->error_tracker = TRUE;
          return FALSE;
        }
        elseif (count($synonym_ids) == 1) {
          $synonym_id = $synonym_ids[0];
        }
        // Can't find a synonym in the chado.synonym table, so insert it.
        else {
          $values = [
            'name' => $synonym,
            'type_id' => $synonym_type_id,
            'synonym_sgml' => '',
          ];
          $result = $this->chado_connection->insert('1:synonym')
            ->fields($values)
            ->execute();

          // If the primary key is not available, then the insert failed.
          if (!$result) {
            $this->logger->error("Insertion of \"@synonym\" into chado.synonym failed.", ['@synonym' => $synonym]);
            $this->error_tracker = TRUE;
            return FALSE;
          }
          else {
            $synonym_id = $result;
          }
        }
        // ------------------------------------------------------------------------
        // Create a synonym-stock connection via chado.stock_synonym
        // ------------------------------------------------------------------------
        // First check if this stock-synonym connection already exists
        $synonym_stock_query = $this->chado_connection->select('1:stock_synonym', 'ss')
          ->fields('ss', ['stock_synonym_id'])
          ->condition('ss.synonym_id', $synonym_id, '=')
          ->condition('ss.stock_id', $stock_id, '=');
        $synonym_stock_record = $synonym_stock_query->execute()->fetchAll();

        // Make sure there aren't 2 or more records
        // Should not be possible due to a unique constraint.
        if (count($synonym_stock_record) >= 2) {
          $this->logger->error("Found more than one stock-synonym connection for stock ID \"@stock\" and synonym \"@synonym\" in chado.stock_synonym.", [
            '@stock' => $stock_id,
            '@synonym' => $synonym,
          ]);
          $this->error_tracker = TRUE;
          return FALSE;
        }
        // If 1 result was returned, just ignore it and move on.
        // Otherwise, create it.
        elseif (count($synonym_stock_record) == 0) {
          $values = [
            'synonym_id' => $synonym_id,
            'stock_id' => $stock_id,
          // Set to the NULL publication and hopefully someone will update it
          // later :)
            'pub_id' => '1',
          ];
          $result = $this->chado_connection->insert('1:stock_synonym')
            ->fields($values)
            ->execute();

          // If the primary key is not available, then the insert failed.
          if (!$result) {
            $this->logger->error("Insertion of stock ID \"@stock\" and synonym \"@synonym\" into chado.stock_synonym failed.", [
              '@stock' => $stock_id,
              '@synonym' => $synonym,
            ]);
            $this->error_tracker = TRUE;
            return FALSE;
          }
        }

        // ------------------------------------------------------------------------
        // Lastly, check if our synonym name is in the stock table. If yes, THEN
        // create a stock_relationship to connect these 2 stocks (ie: the
        // current stock and the stock matching the name of the synonym).
        // ------------------------------------------------------------------------
        $stock_relationship_type_id = $this->getCvterm('stock_relationship_type_synonym');

        $stock_query = $this->chado_connection->select('1:stock', 'st')
          ->fields('st', ['stock_id'])
          ->condition('st.name', $synonym, '=')
          ->condition('st.organism_id', $organism_id, '=');
        $stock_record = $stock_query->execute()->fetchAll();

        // Make sure there aren't 2 or more records.
        if (count($stock_record) >= 2) {
          $this->logger->notice("Found more than one match for synonym name \"@synonym\" in chado.stock.", ['@synonym' => $synonym]);
        }
        elseif (count($stock_record) == 1) {
          // Query the stock_relationship table to see if this relationship
          // already exists.
          $stock_id_of_synonym = $stock_record[0]->stock_id;
          $stock_relationship_query = $this->chado_connection->select('1:stock_relationship', 'str')
            ->fields('str', ['stock_relationship_id'])
            ->condition('str.subject_id', $stock_id_of_synonym, '=')
            ->condition('str.object_id', $stock_id, '=')
            ->condition('type_id', $stock_relationship_type_id, '=');
          $stock_relationship_record = $stock_relationship_query->execute()->fetchAll();
          // If 2+ relationships exist, then report an error.
          if (count($stock_relationship_record) >= 2) {
            $this->logger->error("Found more than one stock relationship for synonym name \"@synonym\" and stock ID \"@stock\" in chado.stock_relationship.", [
              '@synonym' => $synonym,
              '@stock' => $stock_id,
            ]);
            $this->error_tracker = TRUE;
            return FALSE;
          }
          // If 1 result, carry on.
          // If no results, create the stock relationship.
          if (count($stock_relationship_record) == 0) {
            $values = [
              'subject_id' => $stock_id_of_synonym,
              'type_id' => $stock_relationship_type_id,
              'object_id' => $stock_id,
            ];
            $result = $this->chado_connection->insert('1:stock_relationship')
              ->fields($values)
              ->execute();

            // If the primary key is not available, then the insert failed.
            if (!$result) {
              $this->logger->error("Insertion of stock ID \"@stock\" and stock ID of its synonym \"@sid_synonym\" into chado.stock_relationship failed.", [
                '@stock' => $stock_id,
                '@sid_synonym' => $stock_id_of_synonym,
              ]);
              $this->error_tracker = TRUE;
              return FALSE;
            }
          }
        }
        else {
          $this->logger->notice("Synonym \"@synonym\" was not found in the stock table, so no stock_relationship was made with stock ID \"@stock\".", [
            '@synonym' => $synonym,
            '@stock' => $stock_id,
          ]);
        }
      }
      // Cycled through all the synonyms by this point, and if false hasn't been
      // returned, then return true.
      return TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function postRun() {
    // Nothing to clean up.
  }

  /**
   * {@inheritDoc}
   *
   * @see TripalImporter::formSubmit()
   */
  public function formSubmit($form, &$form_state) {
    // Display successful message to user if file import was without any error.
    $this->service_Messenger
      ->addStatus($this->t('<b>Your file import was successful and a Job Process Request has been created to securely save your data.</b>'));
  }

  /**
   * Describe the upload format including column descriptions + template file.
   *
   * Class TripalImporterBase is the parent class of this method and additional
   * documentation is available in reference link below.
   *
   * NOTE: This method supports full HTML markup output.
   *
   * All relevant information relating to expected column headers and usage
   * notes are laid out using the theme 'importer_header'. This is rendered
   * using the referenced TWIG file below.
   *
   * A template generator service is utilized to provide a downloadable file
   * template, pre-configured to contain all headers required. The link to
   * this template file is also formatted using the theme 'importer_header'.
   *
   * @return string
   *   The fully rendered HTML string produced by the 'importer_header' theme
   *   with the pertinent variables supplied by this method.
   *
   * @see Drupal\tripal\TripalImporter\TripalImporterBase::describeUploadFileFormat()
   * @see templates\trpcultivate-phenotypes-template-importer-header.html.twig
   */
  public function describeUploadFileFormat() {
    // A template file has been generated and is ready for download.
    $importer_id = $this->plugin_definition['id'];

    // Only the header names are needed for making the template file, so pull
    // them out into a new array.
    $column_headers = array_column($this->headers, 'name');

    // File types 'file_types' annotation definition of this importer.
    // The first item in the definition list will be used as the primary
    // file extension of the template file.
    // File MIME type and delimiter are based on mapping information defined
    // in the validator base and file types validator trait.
    $file_extensions = $this->plugin_definition['file_types'];

    $file_link = $this->service_FileTemplate
      ->generateFile($importer_id, $column_headers, $file_extensions);

    // Additional notes to the headers.
    $notes = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Your file includes a header row.'),
        $this->t('The order/spelling of your columns matches the above list.'),
        $this->t('For all required columns, each row contains a value.'),
      ],
      '#attributes' => ['class' => ['importer-notes-list']],
    ];

    // Render the header and notes/lists in a template and use the file link as
    // the value to href attribute of the link to download a template file.
    $supported_file_extensions = implode(', ', $file_extensions);

    $build = [
      '#theme' => 'describe_header_window',
      '#data' => [
        'headers' => $this->headers,
        'file_extensions' => $supported_file_extensions,
        'notes' => $notes,
        'template_file' => $file_link,
      ],
    ];

    return $this->service_Renderer->renderInIsolation($build);
  }

}
