<?php

namespace Drupal\Tests\trpcultivate_germplasm\Kernel\TripalImporter\GermplasmAccessionImporter;

use Drupal\Core\Form\FormState;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\trpcultivate_germplasm\Plugin\TripalImporter\GermplasmAccessionImporter;
use Drupal\Tests\trpcultivate\Traits\TripalCultivateImporterTestTrait;
use Drupal\Tests\tripal_chado\Kernel\ChadoTestKernelBase;
use Drupal\Tests\trpcultivate_germplasm\Traits\GermplasmAccessionImporterTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the formValidate() functionality of the Accession Importer.
 *
 * @group crossImporter
 */
#[Group('tripal-importer')]
#[Group('chado-importer')]
#[Group('importer-germplasm-accession')]
#[RunTestsInSeparateProcesses]
class GermplasmAccessionImporterFormValidateTest extends ChadoTestKernelBase {

  use UserCreationTrait;
  use GermplasmAccessionImporterTestTrait;
  use TripalCultivateImporterTestTrait;

  /**
   * Theme used in the test environment.
   *
   * @var string
   */
  protected string $defaultTheme = 'stark';

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'tripal',
    'tripal_chado',
    'tripal_layout',
    'trpcultivate',
    'trpcultivate_germplasm',
  ];

  /**
   * The importer form.
   *
   * @var \Drupal\trpcultivate_germplasm\Plugin\TripalImporter\GermplasmAccessionImporter
   */
  protected GermplasmAccessionImporter $importer;

  /**
   * The config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $config_factory;

  /**
   * A Database query interface for querying Chado using Tripal DBX.
   *
   * @var \Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * A default listing of annotations associated with our importer.
   *
   * @var array
   */
  protected array $definitions = [
    'test-accession-importer' => [
      'id' => 'trpcultivate-germplasm-accession',
      'label' => 'Tripal Cultivate: Germplasm Accessions',
      'description' => 'Imports germplasm accessions into Chado with metadata meeting BrAPI standards.',
      'file_types' => ["tsv"],
      'use_analysis' => FALSE,
      'require_analysis' => FALSE,
      'upload_title' => 'Germplasm Accession Import',
      'upload_description' => 'This should not be visible!',
      'button_text' => 'Import Germplasm Accessions',
      'file_upload' => TRUE,
      'file_load' => TRUE,
      'file_remote' => TRUE,
      'file_required' => TRUE,
      'cardinality' => 1,
    ],
  ];

  /**
   * The path to tripalcultivate_germplasm module.
   *
   * @var string
   */
  private string $module_path;

  /**
   * Make the organism ID accessible by all the functions.
   *
   * @var int
   */
  public $organism_id;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Ensure we see all logging in tests.
    \Drupal::state()->set('is_a_test_environment', TRUE);

    // Open connection to Chado.
    $this->chado_connection = $this->getTestSchema(ChadoTestKernelBase::PREPARE_TEST_CHADO);

    // Ensure we can access file_managed related functionality from Drupal.
    // ... users need access to system.action config?
    $this->installConfig(['system', 'trpcultivate_germplasm', 'trpcultivate']);
    // ... managed files are associated with a user.
    $this->installEntitySchema('user');
    // ... Finally the file module + tables itself.
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('tripal_chado', ['tripal_custom_tables']);
    // Ensure we have our tripal import tables.
    $this->installSchema('tripal', ['tripal_import', 'tripal_jobs']);
    // Create and log-in a user.
    $this->setUpCurrentUser();

    // We need to mock the logger to test the progress reporting.
    $container = \Drupal::getContainer();
    $mock_logger = $this->getMockBuilder(TripalLogger::class)
      ->onlyMethods(['notice', 'error'])
      ->getMock();
    $mock_logger->method('notice')
      ->willReturnCallback(function ($message, $context, $options) {
         print str_replace(array_keys($context), $context, $message);
         return NULL;
      });
    $mock_logger->method('error')
      ->willReturnCallback(function ($message, $context, $options) {
        print str_replace(array_keys($context), $context, $message);
        return NULL;
      });
    $container->set('tripal.logger', $mock_logger);
    $this->logger = $mock_logger;

    $this->module_path = $this->container->get('module_handler')
      ->getModule('trpcultivate_germplasm')
      ->getPath();

    $this->config_factory = \Drupal::configFactory();
    $this->importer = new GermplasmAccessionImporter(
      [],
      'trpcultivate-germplasm-accession',
      $this->definitions,
      $this->chado_connection,
      $container->get('tripal_chado.chado_buddy'),
      $container->get('plugin.manager.trpcultivate_validator'),
      $this->config_factory,
      $container->get('trpcultivate.template_generator'),
      $container->get('entity_type.manager'),
      $container->get('renderer'),
      $container->get('messenger'),
      $container->get('tripal.logger'),
      $container->get('tripal.fileretriever'),
      $container->get('tripal.backend_publish'),
    );

    $subtaxa_cvterm_id = $this->getCVtermID('TAXRANK', '0000023');
    $this->importer->setCVterm('accession', 9);
    $this->importer->setCVterm('subtaxa', $subtaxa_cvterm_id);
    $this->importer->setCVterm('institute_code', 10);
    $this->importer->setCVterm('institute_name', 11);
    $this->importer->setCVterm('country_of_origin_code', 12);
    $this->importer->setCVterm('biological_status_of_accession_code', 13);
    $this->importer->setCVterm('breeding_method_DbId', 14);
    $this->importer->setCVterm('pedigree', 15);
    $this->importer->setCVterm('synonym', 16);
    $this->importer->setCVterm('stock_relationship_type_synonym', 17);

    // Create the stock_synonym table.
    $this->createStockSynonymTable();

    // Insert our organism.
    $subtaxa_cvterm_id = $this->importer->getCVterm('subtaxa');
    $this->organism_id = $this->chado_connection->insert('1:organism')
      ->fields([
        'genus' => 'Tripalus',
        'species' => 'databasica',
        'infraspecific_name' => 'chadoii',
        'type_id' => $subtaxa_cvterm_id,
      ])
      ->execute();

    // Insert an external db.
    $this->chado_connection->insert('1:db')
      ->fields([
        'name' => 'TestDB',
      ])
      ->execute();
  }

  /**
   * Data Provider: provides files with expected validation result.
   *
   * @return array
   *   Each scenario is an array with the following:
   *   - The genus that gets selected in the dropdown of the form
   *   - The filename of the test file used for this scenario (test files are
   *     located in: tests/src/Fixtures/CrossImporterFiles/)
   *   - An array indicating the expected validation results:
   *     - Each key is the unique name of a feedback line provided to the UI
   *       through processValidationMessages(). Currently, there is a feedback
   *       line for each unique validator instance that was instantiated by the
   *       configureValidators() method in the Importer class.
   *       - 'status': [REQUIRED] One of 'pass', 'todo', or 'fail'
   *       - 'title': [REQUIRED if 'status' = 'fail'] A string that matches the
   *         title set in processValidationMessages() method in the Importer
   *         class for this validator instance.
   *       - 'details': [REQUIRED if 'status' = 'fail'] A string that is ideally
   *         unique to the scenario that is expected to be in the render array.
   *   - an integer indicating the number of form validation messages we expect
   *     to see when the form is submitted.
   *     NOTE: These validation messages are produced by the form via Drupal and
   *     are not related to this module's use of validator plugins.
   */
  public static function provideFilesForValidation() {

    // Set our default variables for genus and program.
    // Both of these value have been added in our setup, so we know they should
    // be available.
    $valid_genus = 'Tripalus';

    $num_form_validation_messages = 0;

    $scenarios = [];

    // #0: File is empty.
    $scenarios[] = [
      $valid_genus,
      'empty_file.tsv',
      [
        'valid_data_file' => [
          'title' => 'File is valid and not empty',
          'status' => 'fail',
          'details' => 'The file provided has no contents in it to import. Please ensure your file has the expected header row and at least one row of data.',
        ],
        'valid_delimited_file' => ['status' => 'todo'],
        'valid_header' => ['status' => 'todo'],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #1: Header is improperly delimited, with proper data rows.
    $scenarios[] = [
      $valid_genus,
      'improperly_delimited_header_with_data.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => [
          'title' => 'Improper number of columns',
          'status' => 'fail',
          'details' => 'I dunno',
        ],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #2: 2nd row of file is improperly delimited.
    $scenarios[] = [
      $valid_genus,
      'correct_header_improperly_delimited_data_row.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => [
          'title' => 'Lines are properly delimited',
          'status' => 'fail',
          'details' => 'This importer requires a minimum number of 4 columns for each line. The following lines do not contain the expected number of columns.',
        ],
        // Since the header row has the correct number of columns, validation
        // for valid_header is expected to pass.
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #3: Contains correct header but no data.
    // Never reaches the validators for data-row since file content is empty.
    $scenarios[] = [
      $valid_genus,
      'correct_header_no_data.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #4: Contains incorrect header and one line of correct data.
    $scenarios[] = [
      $valid_genus,
      'incorrect_header_with_data.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => [
          'title' => 'File has all of the column headers expected',
          'status' => 'fail',
          'details' => 'One or more of the column headers in the input file does not match what was expected. Please check if your column header is in the correct order and matches the template exactly.',
        ],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #5: Contains correct header + 1 line with empty Cross Number/Unique Name.
    $scenarios[] = [
      $valid_genus,
      'correct_header_emptycell_accessionnumber.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => [
          'title' => 'Required cells contain a value',
          'status' => 'fail',
          'details' => 'The following line number and column header combinations were empty, but a value is required.',
        ],
        'valid_organism' => ['status' => 'pass'],
      ],
      $num_form_validation_messages,
    ];

    // #6: Provides a non-existent organism.
    $scenarios[] = [
      $valid_genus,
      'correct_header_nonexistent_organism.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'pass'],
        'valid_organism' => [
          'title' => 'Missing organism(s) in the database',
          'status' => 'fail',
          'details' => 'The following organisms do not match any existing in this site. Please make sure you have entered the full scientific names exactly as they appear on their organism pages, or contact your administrator to have them added if they do not yet exist.',
        ],
      ],
      $num_form_validation_messages,
    ];

    return $scenarios;
  }

  /**
   * Tests the validation aspect of the importer form.
   *
   * @param string $submitted_genus
   *   The genus that is submitted with the form.
   * @param string $filename
   *   The name of the file being tested. (Test files are located in
   *   tests/src/Fixtures/CrossImporterFiles/)
   * @param array $expected_validator_results
   *   An array that is keyed by the unique name of each validator instance
   *   (these names are declared in the configureValidators() method in the
   *   importer class). Each validator instance in the array is further
   *   keyed by the following. Some are required but others are optional,
   *   dependent upon the expected validation results.
   *   - 'status': [REQUIRED] One of 'pass', 'todo', or 'fail'.
   *   - 'title': [REQUIRED if 'status' = 'fail'] A string that matches the
   *     title set in processValidationMessages() method in the importer
   *     class for this validator instance.
   *   - 'details': [REQUIRED if 'status' = 'fail'] A string that is ideally
   *     unique to the scenario that is expected to be in the render array.
   * @param int $expected_num_form_validation_errors
   *   The number of form validation messages we expect to see when the form is
   *   submitted. NOTE: These validation messages are produced by the form via
   *   Drupal and are not related to this module's use of validator plugins.
   *
   * @dataProvider provideFilesForValidation
   */
  #[DataProvider('provideFilesForValidation')]
  public function testAccessionFormValidation(string $submitted_genus, string $filename, array $expected_validator_results, int $expected_num_form_validation_errors) {

    $formBuilder = \Drupal::formBuilder();
    $form_id = 'Drupal\tripal\Form\TripalImporterForm';
    $plugin_id = 'trpcultivate-germplasm-accession';

    // Create a file to upload.
    $file = $this->createTestFile([
      'filename' => $filename,
      'content' => [
        'file' => $filename,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/AccessionImporterFiles/',
      ],
    ]);

    // Setup the form_state.
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$plugin_id]);

    // Submit our genus.
    $form_state->setValue('genus', $submitted_genus);

    // Submit our file.
    $form_state->setValue('file_upload', $file->id());

    // Now try validation!
    $formBuilder->submitForm($form_id, $form_state);
    // And retrieve the form that would be shown after the above submit.
    $form = $formBuilder->retrieveForm($form_id, $form_state);

    // Check that we did validation.
    $this->assertTrue($form_state->isValidationComplete(),
      "We expect the form state to have been updated to indicate that validation is complete.");

    // Looking for form validation errors.
    $form_validation_messages = $form_state->getErrors();
    $helpful_output = [];
    foreach ($form_validation_messages as $element => $markup) {
      $helpful_output[] = $element . " => " . (string) $markup;
    }

    // Compare number of form validation errors received to the number expected.
    $this->assertCount(
      $expected_num_form_validation_errors,
      $form_validation_messages,
      "The number of form state errors we expected (" . $expected_num_form_validation_errors . ") does not match what we received: " . implode(" AND ", $helpful_output)
    );
    // Confirm that there is a validation window open.
    $this->assertArrayHasKey('validation_result', $form,
      "We expected a validation failure reported via our plugin setup but it's not showing up in the form.");
    $validation_element_data = $form['validation_result']['#data']['validation_result'];

    // Now check our expectations are met.
    foreach ($expected_validator_results as $validation_plugin => $expected) {
      // Check status.
      $this->assertEquals(
        $expected['status'],
        $validation_element_data[$validation_plugin]['status'],
        "We expected the form validation element to indicate the $validation_plugin plugin had the specified status."
      );
      // We don't want the value of 'details' in $expectations (from the data
      // provider) to be empty since assertStringContainsString() will evaluate
      // to true in that scenario. It can be tempting to set it to empty and
      // then come back to it when you figure out what the expected string
      // should be- just don't do it!
      if (array_key_exists('details', $expected)) {
        $this->assertNotEmpty(
          $expected['details'],
          "An empty string was provided with a 'details' key within the data provider - trust me, don't do that!"
        );

        // Now check details.
        $this->assertIsArray(
          $validation_element_data[$validation_plugin]['details'],
          "We expected the details for $validation_plugin to be an array, but it is not."
        );

        // Check for the key #type which is common in all render arrays.
        $this->assertArrayHasKey('#type', $validation_element_data[$validation_plugin]['details'], "We expected the details for $validation_plugin to be a render array by having the #type key, but it does not.");

        // Walk recursively through the render array, and report whether our
        // 'details' item is present in the array or not.
        $item_to_find = $expected['details'];
        $found = FALSE;
        array_walk_recursive(
          $validation_element_data[$validation_plugin]['details'],
          function ($item, $key) use (&$found, $item_to_find) {
            if ($item == $item_to_find) {
              $found = TRUE;
            }
          }
        );

        $this->assertTrue($found, "We expected to find \"$item_to_find\" in the
        resulting render array for $validation_plugin failures, but did not.");
      }
    }

    // Assert that the default value of genus field is the genus
    // entered/selected, indicating that on form validate error, the form was
    // not submitted and reloaded with the genus value as default.
    $this->assertEquals(
      $form_state->getValue('genus'),
      $submitted_genus,
      'The import form should set the default value of genus to the genus entered if the form was not submitted due to validation error.'
    );

    // If the form was not submitted due to validation error, check to ensure
    // that no Tripal Job was created in the process.
    $tripal_jobs = $this->chado_connection->query(
      'SELECT job_id FROM {tripal_jobs} ORDER BY job_id DESC LIMIT 1'
    )
      ->fetchField();

    $this->assertFalse(
      $tripal_jobs,
      'A failed import due to validation error that did not submit should not create a job request.'
    );
  }

}
