<?php

namespace Drupal\Tests\trpcultivate_germplasm\Kernel\TripalImporter\GermplasmCrossImporter;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormState;
use Drupal\Tests\tripal_chado\Kernel\ChadoTestKernelBase;
use Drupal\Tests\trpcultivate\Traits\TripalCultivateImporterTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\trpcultivate_germplasm\Plugin\TripalImporter\GermplasmCrossImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the formValidate() functionality of the Cross Importer.
 *
 * @group crossImporter
 */
#[Group('tripal-importer')]
#[Group('chado-importer')]
#[Group('importer-germplasmcross')]
#[RunTestsInSeparateProcesses]
class GermplasmCrossImporterFormValidateTest extends ChadoTestKernelBase {

  use UserCreationTrait;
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
   * A Database query interface for querying Chado using Tripal DBX.
   *
   * @var \Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * The config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $config_factory;

  /**
   * Our instance of the Cross Importer for testing.
   *
   * @var Drupal\trpcultivate_germplasm\Plugin\TripalImporter\GermplasmCrossImporter
   */
  protected GermplasmCrossImporter $importer;

  /**
   * A default listing of annotations associated with our importer.
   *
   * @var array
   */
  protected array $definitions = [
    'test-cross-importer' => [
      'id' => 'trpcultivate-germplasm-cross-importer',
      'label' => 'Tripal Cultivate: Germplasm Cross Importer',
      'description' => 'Loads germplasm crosses into the system. This is useful for large datasets to ease the upload process.',
      'file_types' => ["tsv"],
      'use_analysis' => FALSE,
      'require_analysis' => FALSE,
      'upload_title' => 'Germplasm Cross Data File*',
      'upload_description' => 'This should not be visible!',
      'button_text' => 'Import',
      'file_upload' => TRUE,
      'file_load' => FALSE,
      'file_remote' => FALSE,
      'file_required' => FALSE,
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
    $this->installConfig(['system', 'trpcultivate', 'trpcultivate_germplasm']);
    $this->installSchema('tripal_chado', ['tripal_cv_obo', 'tripal_custom_tables', 'tripal_mviews']);
    $this->prepareEnvironment(['TripalTerm', 'TripalImporter']);
    $this->setUpCurrentUser();
    // We need to add the cv/db materialized views for OboImporter:postRun().
    $this->populateMviewSql();
    $this->container->get('trpcultivate_germplasm.setup_module')->installTerms();

    // We need to mock the logger to test the progress reporting.
    $container = \Drupal::getContainer();
    $mock_logger = $this->getMockBuilder(TripalLogger::class)
      ->onlyMethods(['notice', 'error'])
      ->getMock();
    $mock_logger->method('error')
      ->willReturnCallback(function ($message, $context, $options) {
        // @todo Revisit print out of log messages, but perhaps setting an
        // option for log messages to not print to the UI?
        // print str_replace(array_keys($context), $context, $message);
        return NULL;
      });
    $container->set('tripal.logger', $mock_logger);

    $this->module_path = $this->container->get('module_handler')
      ->getModule('trpcultivate_germplasm')
      ->getPath();

    $config_factory = \Drupal::configFactory();

    // Configure only the cvterms that we need.
    $cvterm_ids = [
      'progeny' => 100,
      'cross_type' => 105,
      'maternal_parent' => 101,
      'paternal_parent' => 102,
      'crossing_block_year' => 103,
      'crossing_block_season' => 104,
    ];

    // Mock the config factory to return our cvterm IDs.
    $germplasm_config = $this->createMock(Config::class);
    $germplasm_config
      ->method('get')
      ->willReturnMap([
        ['terms.progeny', $cvterm_ids['progeny']],
        ['terms.cross_type', $cvterm_ids['cross_type']],
        ['terms.maternal_parent', $cvterm_ids['maternal_parent']],
        ['terms.paternal_parent', $cvterm_ids['paternal_parent']],
        ['terms.crossing_block_year', $cvterm_ids['crossing_block_year']],
        ['terms.crossing_block_season', $cvterm_ids['crossing_block_season']],
      ]);

    // We have to mock the tripalcultivate.settings config to return the
    // directory for template files as well since we overide the config factory
    // with our mock config.
    $base_config = $this->createMock(Config::class);
    $base_config
      ->method('get')
      ->willReturnMap([
        // Calling get('directory').
        [
          'directory',
          [
            'template_file' => 'public://tripalcultivate/template_file/',
          ],
        ],
        // Calling get('directory.template_file').
        [
          'directory.template_file',
          'public://tripalcultivate/template_file/',
        ],
      ]);

    // Also mock the system.theme config.
    $system_config = $this->createMock(Config::class);
    $system_config
      ->method('get')
      ->willReturnMap([
        ['default', 'olivero'],
        ['admin', 'claro'],
      ]);

    // Mock the tripal.settings config to return the test schema base names.
    $tripal_config = $this->createMock(Config::class);
    $tripal_config->method('get')
      ->with('test_schema_base_names')
      ->willReturn([
        'default' => '_test_biodb',
        'chado' => '_test_chado',
      ]);

    // Mock the tripal_chado.settings config to return the test schema name.
    $tripal_chado_config = $this->createMock(Config::class);
    $tripal_chado_config->method('get')
      ->with('default_schema')
      ->willReturn('testchado');

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory
      ->method('get')
      ->willReturnMap([
        ['trpcultivate_germplasm.settings', $germplasm_config],
        ['trpcultivate.settings', $base_config],
        ['system.theme', $system_config],
        ['tripal.settings', $tripal_config],
        ['tripal_chado.settings', $tripal_chado_config],
      ]);

    // Required by Drupal's configuration caching.
    $config_factory->method('getCacheKeys')
      ->willReturn(['global_overrides']);

    // Required by Drupal's configuration entity storage.
    $config_factory->method('loadMultiple')
      ->willReturn([]);

    $this->container->set('config.factory', $config_factory);

    // Insert our valid organisms.
    $organism_id_1 = $this->chado_connection->insert('1:organism')
      ->fields([
        'genus' => 'Tripalus',
        'species' => 'databasica',
      ])
      ->execute();
    $this->assertIsNumeric($organism_id_1,
      "We were not able to create an organism for testing.");

    $organism_id_2 = $this->chado_connection->insert('1:organism')
      ->fields([
        'genus' => 'Lens',
        'species' => 'ervoides',
      ])
      ->execute();
    $this->assertIsNumeric($organism_id_2,
      "We were not able to create an organism for testing.");

    // Insert a Program ID.
    $cvterm_id = $this->getCVtermID('rdfs', 'type');
    $this->assertIsNumeric($cvterm_id,
    'We were not able to get the cvterm_id we need for creating Program ID dbprop records.');

    // Get the db_id for inserting Program IDs.
    $program_name = 'Test Program';
    $program_record_id = $this->chado_connection->insert('1:db')
      ->fields([
        'name' => $program_name,
      ])
      ->execute();
    $this->assertIsNumeric($program_record_id,
      'We were not able to create the program "' . $program_name . '" in the db table for testing.');
    // Create the dbprop record and link it to the db record.
    $dbprop_id = $this->chado_connection->insert('1:dbprop')
      ->fields([
        'db_id' => $program_record_id,
        'type_id' => $cvterm_id,
        'value' => 'Program ID',
      ])
      ->execute();
    $this->assertIsNumeric($dbprop_id,
      'We were not able to create the dbprop record for program "' . $program_name . '" for testing.');

    // Insert test germplasm for Maternal Parent and Paternal Parent columns.
    // 121S and 122S appear as the value of both Maternal Germplasm and Paternal
    // Germplasm column-row combinations in the file:
    // correct_header_invalid_season.tsv.
    $parental_stocks = ['121S', '122S'];
    foreach ($parental_stocks as $stock_name) {
      $parental_stock_id = $this->chado_connection->insert('1:stock')
        ->fields([
          'organism_id' => $organism_id_1,
          'name' => $stock_name,
          'dbxref_id' => 1,
          'uniquename' => $program_name . ':' . $stock_name,
          'description' => '',
          'type_id' => $cvterm_ids['progeny'],
          'is_obsolete' => 'f',
        ])
        ->execute();
      $this->assertIsNumeric($parental_stock_id, 'We were not able to create the parental stock "' . $stock_name . '" for testing.');

      // Insert the cross type as a stockprop record.
      $stockprop_id = $this->chado_connection->insert('1:stockprop')
        ->fields([
          'stock_id' => $parental_stock_id,
          'type_id' => $cvterm_ids['cross_type'],
          'value' => 'single',
        ])
        ->execute();
      $this->assertIsNumeric($stockprop_id, 'We were not able to create the stockprop record for cross_type for parental stock "' . $stock_name . '" for testing.');
    }
  }

  /**
   * Data Provider: provides files with expected validation result.
   *
   * @return array
   *   Each scenario is an array with the following:
   *   - The genus that gets selected in the dropdown of the form
   *   - The Program ID that gets selected in the dropdown of the form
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
    $valid_program = 'Test Program';

    $num_form_validation_messages = 0;

    $scenarios = [];

    // #0: File is empty.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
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
        'valid_season' => ['status' => 'todo'],
        'germplasm_name_exists' => ['status' => 'todo'],
        'valid_cross_type' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #1: Header is improperly delimited, with proper data rows.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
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
        'valid_season' => ['status' => 'todo'],
        'germplasm_name_exists' => ['status' => 'todo'],
        'valid_cross_type' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #2: 2nd row of file is improperly delimited.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_improperly_delimited_data_row.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => [
          'title' => 'Lines are properly delimited',
          'status' => 'fail',
          'details' => 'This importer requires a minimum number of 7 columns for each line. The following lines do not contain the expected number of columns.',
        ],
        // Since the header row has the correct number of columns, validation
        // for valid_header is expected to pass.
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
        'valid_season' => ['status' => 'todo'],
        'germplasm_name_exists' => ['status' => 'todo'],
        'valid_cross_type' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #3: Contains correct header but no data.
    // Never reaches the validators for data-row since file content is empty.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_no_data.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'todo'],
        'valid_organism' => ['status' => 'todo'],
        'valid_season' => ['status' => 'todo'],
        'germplasm_name_exists' => ['status' => 'todo'],
        'valid_cross_type' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #4: Contains incorrect header and one line of correct data.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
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
        'valid_season' => ['status' => 'todo'],
        'germplasm_name_exists' => ['status' => 'todo'],
        'valid_cross_type' => ['status' => 'todo'],
      ],
      $num_form_validation_messages,
    ];

    // #5: Contains correct header + 1 line with empty Cross Number/Unique Name.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_emptycell_crossnumber.tsv',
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
        'valid_season' => ['status' => 'pass'],
        'germplasm_name_exists' => ['status' => 'pass'],
        'valid_cross_type' => ['status' => 'pass'],
      ],
      $num_form_validation_messages,
    ];

    // #6: Contains correct header and one line containing an invalid season.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_invalid_season.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'pass'],
        'valid_organism' => ['status' => 'pass'],
        'valid_season' => [
          'title' => 'Values in column "Season" are valid',
          'status' => 'fail',
          'details' => 'The following line number and column combinations did not contain one of the following allowed values: "Winter", "Spring", "Summer", "Fall". Note that values should be case sensitive. <strong>If any cell in the table below is empty, then the value given in the file for that cell was one of the allowed values.</strong>',
        ],
        'germplasm_name_exists' => ['status' => 'pass'],
        'valid_cross_type' => ['status' => 'pass'],
      ],
      $num_form_validation_messages,
    ];

    // #7: Contains a non-existant maternal parent on row 3.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_nonexistent_maternal_parent.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'pass'],
        'valid_organism' => ['status' => 'pass'],
        'valid_season' => ['status' => 'pass'],
        'germplasm_name_exists' => [
          'title' => 'Germplasm exist(s) in the database',
          'status' => 'fail',
          'details' => 'The following germplasm names do not match any existing in this site. Please make sure you have entered the names exactly as they appear on the germplasm pages or contact your administrator to have them added if they do not yet exist.',
        ],
        'valid_cross_type' => ['status' => 'pass'],
      ],
      $num_form_validation_messages,
    ];

    // #8: Provides a non-existent organism by genus+species combination
    // even though the genus and the species exist separately.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_nonexistent_organism.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'pass'],
        'valid_organism' => [
          'title' => 'Organism(s) exist(s) in the database',
          'status' => 'fail',
          'details' => 'The following organisms do not match any existing in this site. Please ensure that the genus selected and each species listed in your input file combine to form a valid scientific name. Contact your administrator to have the organism(s) added if they do not yet exist.',
        ],
        'valid_season' => ['status' => 'pass'],
        'germplasm_name_exists' => ['status' => 'pass'],
        'valid_cross_type' => ['status' => 'pass'],
      ],
      $num_form_validation_messages,
    ];

    // #9: Contains correct header and one line containing an invalid crosstype.
    $scenarios[] = [
      $valid_genus,
      $valid_program,
      'correct_header_invalid_cross_type.tsv',
      [
        'valid_data_file' => ['status' => 'pass'],
        'valid_delimited_file' => ['status' => 'pass'],
        'valid_header' => ['status' => 'pass'],
        'empty_cell' => ['status' => 'pass'],
        'valid_organism' => ['status' => 'pass'],
        'valid_season' => ['status' => 'pass'],
        'germplasm_name_exists' => ['status' => 'pass'],
        'valid_cross_type' => [
          'title' => 'Values in column "Cross Type" are valid',
          'status' => 'fail',
          'details' => 'The following line number and column combinations did not contain one of the following allowed values: "single". Note that values should be case sensitive. <strong>If any cell in the table below is empty, then the value given in the file for that cell was one of the allowed values.</strong>',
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
   * @param string $submitted_program
   *   The Program ID that is submitted with the form.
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
  public function testCrossFormValidation(string $submitted_genus, string $submitted_program, string $filename, array $expected_validator_results, int $expected_num_form_validation_errors) {

    $formBuilder = \Drupal::formBuilder();
    $form_id = 'Drupal\tripal\Form\TripalImporterForm';
    $plugin_id = 'trpcultivate-germplasm-cross-importer';

    // Create a file to upload.
    $file = $this->createTestFile([
      'filename' => $filename,
      'content' => [
        'file' => $filename,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/CrossImporterFiles/',
      ],
    ]);

    // Setup the form_state.
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$plugin_id]);

    // Submit our genus.
    $form_state->setValue('genus', $submitted_genus);

    // Submit our program ID.
    $form_state->setValue('program_id', $submitted_program);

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

    // Assert that the default value of program ID field is the one that was
    // entered/selected, indicating that on form validate error, the form was
    // not submitted and reloaded with the genus value as default.
    $this->assertEquals(
      $form_state->getValue('program_id'),
      $submitted_program,
      'The import form should set the default value of program ID to the program ID entered if the form was not submitted due to validation error.'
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

  /**
   * Provides test files for validation with exceptions.
   *
   * @return array
   *   Each scenario is an array with the following:
   *   - The genus that gets selected in the dropdown of the form.
   *   - The Program ID that gets selected in the dropdown of the form.
   *   - The filename of the test file used for this scenario.
   *   - The expected exception message when the selected genus is not valid.
   */
  public static function provideFilesForValidationWithExceptions() {
    return [
      'no_genus_selected' => [
        'input_genus' => '',
        'input_program' => 'Test Program',
        'input_file' => 'correct_header_no_data.tsv',
        'expected_exception' => 'Cannot retrieve an array of organism IDs as one has not been set by either the setOrganismID() or setGenus() method.',
      ],
      'nonexistent_genus_selected' => [
        'input_genus' => 'NonexistentGenus',
        'input_program' => 'Test Program',
        'input_file' => 'correct_header_no_data.tsv',
        'expected_exception' => 'Cannot retrieve an array of organism IDs as one has not been set by either the setOrganismID() or setGenus() method.',
      ],
    ];
  }

  /**
   * Tests form validation when the selected genus is not valid.
   *
   * @param string $input_genus
   *   The genus that is submitted with the form.
   * @param string $input_program
   *   The Program ID that is submitted with the form.
   * @param string $input_file
   *   The name of the file being tested.
   * @param string $expected_exception
   *   The expected exception message when the selected genus is not valid.
   *
   * @dataProvider provideFilesForValidationWithExceptions
   */
  #[DataProvider('provideFilesForValidationWithExceptions')]
  public function testCrossFormValidationWithExceptions(string $input_genus, string $input_program, string $input_file, string $expected_exception) {
    $formBuilder = \Drupal::formBuilder();
    $form_id = 'Drupal\tripal\Form\TripalImporterForm';
    $plugin_id = 'trpcultivate-germplasm-cross-importer';

    // Create a file to upload.
    $file = $this->createTestFile([
      'filename' => $input_file,
      'content' => [
        'file' => $input_file,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/CrossImporterFiles/',
      ],
    ]);

    // Setup the form_state.
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$plugin_id]);

    // Submit our genus.
    $form_state->setValue('genus', $input_genus);

    // Submit our program ID.
    $form_state->setValue('program_id', $input_program);

    // Submit our file.
    $form_state->setValue('file_upload', $file->id());

    // Catch the exception thrown when no genus is selected.
    try {
      $formBuilder->submitForm($form_id, $form_state);
    }
    catch (\Exception $e) {
      $this->assertStringContainsString(
        $expected_exception,
        $e->getMessage(),
        'We expected an exception to be thrown when no genus is selected.'
      );
    }
  }

  /**
   * Sets up the two materialized views needed for the importer.
   *
   * The mviews are populated when the importer postRun() is called.
   */
  protected function populateMviewSql() {
    $records = [
      0 => [
        'mview_id' => 1,
        'table_id' => 1,
        'name' => 'cv_root_mview',
        'query' => 'SELECT DISTINCT CVT.name, CVT.cvterm_id, CV.cv_id, CV.name FROM cvterm CVT
          LEFT JOIN cvterm_relationship CVTR ON CVT.cvterm_id = CVTR.subject_id
          INNER JOIN cvterm_relationship CVTR2 ON CVT.cvterm_id = CVTR2.object_id
          INNER JOIN cv CV on CV.cv_id = CVT.cv_id
          WHERE CVTR.subject_id is NULL and CVT.is_relationshiptype = 0 and CVT.is_obsolete = 0',
        'last_update' => 1234567890,
        'status' => 'test',
        'comment' => 'test',
      ],
      1 => [
        'mview_id' => 2,
        'table_id' => 2,
        'name' => 'db2cv_mview',
        'query' => 'SELECT DISTINCT CV.cv_id, CV.name as cvname, DB.db_id, DB.name as dbname, COUNT(CVT.cvterm_id) as num_terms FROM cv CV
          INNER JOIN cvterm CVT on CVT.cv_id = CV.cv_id
          INNER JOIN dbxref DBX on DBX.dbxref_id = CVT.dbxref_id
          INNER JOIN db DB on DB.db_id = DBX.db_id
          WHERE CVT.is_relationshiptype = 0 and CVT.is_obsolete = 0
          GROUP BY CV.cv_id, CV.name, DB.db_id, DB.name ORDER BY DB.name',
        'last_update' => 1234567890,
        'status' => 'test',
        'comment' => 'test',
      ],
    ];

    foreach ($records as $record) {
      $query = $this->container->get('database')->insert('tripal_mviews');
      $query->fields($record);
      $mview_id = $query->execute();
      $this->assertEquals($record['mview_id'], $mview_id, 'Prepared MView record not added.');
    }
  }

}
