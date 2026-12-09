<?php

namespace Drupal\Tests\trpcultivate_germplasm\Kernel\TripalImporter;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Tests\tripal_chado\Kernel\ChadoTestKernelBase;
use Drupal\Tests\trpcultivate\Traits\TripalCultivateImporterTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\trpcultivate_germplasm\Plugin\TripalImporter\GermplasmCrossImporter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests functionality of the run() method of Germplasm Cross Importer.
 *
 * @group tripal-importer
 * @group chado-importer
 * @group importer-germplasmcross
 */
#[Group('tripal-importer')]
#[Group('chado-importer')]
#[Group('importer-germplasmcross')]
#[RunTestsInSeparateProcesses]
class GermplasmCrossImporterRunTest extends ChadoTestKernelBase {

  use UserCreationTrait;
  use TripalCultivateImporterTestTrait;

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
   * An array of parental stock IDs that get created in setUp().
   *
   * The key is the stock name, the value is the stock_id in chado.stock.
   *
   * @var array
   */
  protected array $parental_stock_ids = [];

  /**
   * {@inheritDoc}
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
    $this->installSchema('tripal_chado', ['tripal_cv_obo', 'tripal_custom_tables', 'tripal_mviews']);
    $this->prepareEnvironment(['TripalTerm', 'TripalImporter']);
    // Create and log-in a user.
    $this->setUpCurrentUser();
    // We need to add the cv/db materialized views for OboImporter:postRun().
    $this->populateMviewSql();
    $this->container->get('trpcultivate_germplasm.setup_module')->installTerms();

    // We need to mock the logger to test the progress reporting.
    $container = \Drupal::getContainer();
    $mock_logger = $this->getMockBuilder(TripalLogger::class)
      ->onlyMethods(['error'])
      ->getMock();

    $mock_logger->method('error')
      ->willReturnCallback(function ($message, $context, $options) {
        return NULL;
      });
    $container->set('tripal.logger', $mock_logger);

    $this->module_path = $this->container->get('module_handler')
      ->getModule('trpcultivate_germplasm')
      ->getPath();

    $buddy_manager = $container->get('tripal_chado.chado_buddy');
    $this->config_factory = \Drupal::configFactory();

    $this->importer = new GermplasmCrossImporter(
      [],
      'trpcultivate-germplasm-cross-importer',
      $this->definitions,
      $this->chado_connection,
      $buddy_manager,
      $this->config_factory,
      $container->get('plugin.manager.trpcultivate_validator'),
      $container->get('trpcultivate.template_generator'),
      $container->get('entity_type.manager'),
      $container->get('renderer'),
      $container->get('messenger'),
      $container->get('tripal.logger'),
      $container->get('tripal.fileretriever'),
      $container->get('tripal.backend_publish'),
    );

    // Configure our cvterms.
    $cvterm_values = [
      'progeny' => [
        'cvterm.name' => 'progeny',
        'db.name' => 'PBO',
        'dbxref.accession' => '0000065',
      ],
      'maternal_parent' => [
        'cvterm.name' => 'maternal parent',
        'db.name' => 'TRPC',
        'dbxref.accession' => '0022',
      ],
      'paternal_parent' => [
        'cvterm.name' => 'paternal parent',
        'db.name' => 'TRPC',
        'dbxref.accession' => '0023',
      ],
      'crossing_block_year' => [
        'cvterm.name' => 'Crossing Block Year',
        'db.name' => 'TRPC',
        'dbxref.accession' => '0047',
      ],
      'crossing_block_season' => [
        'cvterm.name' => 'Crossing Block Season',
        'db.name' => 'TRPC',
        'dbxref.accession' => '0046',
      ],
      'cross_type' => [
        'cvterm.name' => 'additionalType',
        'db.name' => 'schema',
        'dbxref.accession' => 'additionalType',
      ],
    ];
    foreach ($cvterm_values as $cvterm => $values) {
      $cvterm_id = $this->getCVtermID($values['db.name'], $values['dbxref.accession']);
      $this->importer->setCvtermId($cvterm, $cvterm_id);
    }

    // Insert an organism.
    $organism_id = $this->chado_connection->insert('1:organism')
      ->fields([
        'genus' => 'Tripalus',
        'species' => 'databasica',
      ])
      ->execute();
    $this->assertIsNumeric($organism_id, 'We were not able to create an organism for testing');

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

    // Insert the parent stocks.
    $parental_stocks = ['121S', '122S', '124S'];
    foreach ($parental_stocks as $stock_name) {
      $parental_stock_id = $this->chado_connection->insert('1:stock')
        ->fields([
          'organism_id' => $organism_id,
          'name' => $stock_name,
          'dbxref_id' => 1,
          'uniquename' => $program_name . ':' . $stock_name,
          'description' => '',
          'type_id' => $this->importer->getCvtermId('progeny'),
          'is_obsolete' => 'f',
        ])
        ->execute();
      $this->assertIsNumeric($parental_stock_id, 'We were not able to create the parental stock "' . $stock_name . '" for testing.');
      // Save the parental stock IDs for one of the tests.
      $this->parental_stock_ids[$stock_name] = $parental_stock_id;

      // Insert the cross type as a stockprop record.
      $stockprop_id = $this->chado_connection->insert('1:stockprop')
        ->fields([
          'stock_id' => $parental_stock_id,
          'type_id' => $this->importer->getCvtermId('cross_type'),
          'value' => 'single',
        ])
        ->execute();
      $this->assertIsNumeric($stockprop_id, 'We were not able to create the stockprop record for cross_type for parental stock "' . $stock_name . '" for testing.');
    }
  }

  /**
   * Tests the Germplasm Cross Importer run() using a simple example file.
   */
  public function testRunWithSimpleExampleFile() {

    $filename = 'crosses_simple.tsv';
    $file = $this->createTestFile([
      'filename' => $filename,
      'content' => [
        'file' => $filename,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/CrossImporterFiles/',
      ],
    ]);

    $run_args = [
      'genus' => 'Tripalus',
      'program_id' => 'Test Program',
    ];

    $file_details = ['fid' => $file->id()];

    $this->importer->createImportJob($run_args, $file_details);
    $this->importer->prepareFiles();
    try {
      $this->importer->run();
    }
    catch (\Exception $e) {
      $this->fail('The Germplasm Cross Importer run() method threw an exception: ' . $e->getMessage());
    }

    // Grab our crosses.
    $expected_crosses = [
      [
        'name' => '123S',
        'program_id' => 'Test Program',
        'genus' => 'Tripalus',
        'maternal_parent' => '121S',
        'maternal_id' => 1,
        'paternal_parent' => '122S',
        'paternal_id' => 2,
        'crossing_block_year' => '2021',
        'crossing_block_season' => 'Winter',
        'cross_type' => 'single',
      ],
      [
        'name' => '125S',
        'program_id' => 'Test Program',
        'genus' => 'Tripalus',
        'maternal_parent' => '121S',
        'maternal_id' => 1,
        'paternal_parent' => '124S',
        'paternal_id' => 3,
        'crossing_block_year' => '2022',
        'crossing_block_season' => 'Spring',
        'cross_type' => 'single',
      ],
    ];
    $number_of_stocks = count($expected_crosses);
    $stock_query = $this->chado_connection->query('WITH last_stocks AS (
      SELECT stock_id, organism_id, dbxref_id, name, uniquename, type_id FROM {1:stock} ORDER BY stock_id DESC LIMIT :limit)
      SELECT * FROM last_stocks ORDER BY stock_id ASC',
      [':limit' => $number_of_stocks])
      ->fetchAll();

    // Grab our parental relationships.
    $relationship_query = $this->chado_connection->query('WITH last_stocks AS (
      SELECT stock_relationship_id, subject_id, object_id, type_id FROM {1:stock_relationship} ORDER BY stock_relationship_id DESC)
      SELECT * FROM last_stocks ORDER BY stock_relationship_id ASC')
      ->fetchAll();

    foreach ($expected_crosses as $index => $expected_cross) {
      $this->assertEquals(
        $expected_cross['name'],
        $stock_query[$index]->name,
        'The stock name for the cross ' . $expected_cross['name'] . ' does not match what we expected.'
      );

      // @todo Check that this stock's organism is the right genus. Ask Lacey
      // for the correct query to do this.
      // Check that the stock is associated with the correct Program ID.
      $expected_uniquename = $expected_cross['program_id'] . ':' . $expected_cross['name'];
      $this->assertEquals(
        $expected_uniquename,
        $stock_query[$index]->uniquename,
        'The uniquename for stock ' . $expected_cross['name'] . ' was expected to be "' . $expected_uniquename . '", but it was not.'
      );

      // Double check the db.name for the stock.dbxref_id is the program ID.
      $dbxref_query = $this->chado_connection->query('SELECT DBX.dbxref_id, DBX.db_id, DBX.accession, DB.name FROM {1:dbxref} DBX
        INNER JOIN {1:db} DB on DBX.db_id = DB.db_id WHERE dbxref_id = :dbxref_id',
        [':dbxref_id' => $stock_query[$index]->dbxref_id])
        ->fetchAll();
      $this->assertEquals(
        $expected_cross['program_id'],
        $dbxref_query[0]->name,
        'The stock ' . $expected_cross['name'] . ' is not associated with the correct Program ID. We expected it to be associated with "' . $expected_cross['program_id'] . '", but it was not.'
      );

      // Since each cross has two parents, calculate the right index to use for
      // the maternal stock_relationship record.
      $rel_index = $index * 2;
      $this->assertEquals(
        $stock_query[$index]->stock_id,
        $relationship_query[$rel_index]->subject_id,
        'We expected ' . $expected_cross['name'] . ' to be the subject of the next maternal relationship, but it was not.',
      );
      $this->assertEquals(
        $expected_cross['maternal_id'],
        $relationship_query[$rel_index]->object_id,
        'We expected the maternal parent for ' . $expected_cross['name'] . ' to be ' . $expected_cross['maternal_parent'] . ', but it was not.',
      );

      // Add one to the relationship index for the paternal record.
      $rel_index = $rel_index + 1;
      $this->assertEquals(
        $stock_query[$index]->stock_id,
        $relationship_query[$rel_index]->subject_id,
        'We expected ' . $expected_cross['name'] . ' to be the subject of the next paternal relationship, but it was not.',
      );
      $this->assertEquals(
        $expected_cross['paternal_id'],
        $relationship_query[$rel_index]->object_id,
        'We expected the paternal parent for ' . $expected_cross['name'] . ' to be ' . $expected_cross['paternal_parent'] . ', but it was not.',
      );

      // Check that our stock has the expected properties.
      $stockprop_query = $this->chado_connection->query('SELECT stockprop_id, stock_id, type_id, value FROM {1:stockprop}
        WHERE stock_id = :stock_id ORDER BY stockprop_id ASC', [':stock_id' => $stock_query[$index]->stock_id])
        ->fetchAll();

      foreach ($stockprop_query as $stockprop) {
        if ($stockprop->type_id == $this->importer->getCvtermId('crossing_block_year')) {
          $this->assertEquals(
            $expected_cross['crossing_block_year'],
            $stockprop->value,
            'The crossing block year for ' . $expected_cross['name'] . ' is ' . $stockprop->value . ', which does not match what we expected (' . $expected_cross['crossing_block_year'] . ').'
          );
        }
        elseif ($stockprop->type_id == $this->importer->getCvtermId('crossing_block_season')) {
          $this->assertEquals(
            $expected_cross['crossing_block_season'],
            $stockprop->value,
            'The crossing block season for ' . $expected_cross['name'] . ' is ' . $stockprop->value . ', which does not match what we expected (' . $expected_cross['crossing_block_season'] . ').'
          );
        }
        elseif ($stockprop->type_id == $this->importer->getCvtermId('cross_type')) {
          $this->assertEquals(
            $expected_cross['cross_type'],
            $stockprop->value,
            'The cross type for ' . $expected_cross['name'] . ' is ' . $stockprop->value . ', which does not match what we expected (' . $expected_cross['cross_type'] . ').'
          );
        }
      }
    }

  }

  /**
   * Data Provider: Scenarios to trigger exceptions in the run.
   *
   * @return array
   *   Each scenario is an array with the following:
   *   - The filename of the test file used for this scenario.
   *   - The genus that gets selected in the form.
   *   - The Program ID that gets selected in the form.
   *   - An array indicating the expected results with the following keys:
   *      - expected_message: the expected exception message for the scenario.
   */
  public static function provideFailingFilesForRun() {
    $scenarios = [];

    // #0: Germplasm already exists.
    $scenarios[] = [
      'correct_header_preexisting_crossnum.tsv',
      'Tripalus',
      'Test Program',
      [
        'expected_message' => 'ERROR:  duplicate key value violates unique constraint',
      ],
    ];

    // #1: Scientific name does not exist (but genus does).
    $scenarios[] = [
      'correct_header_nonexistent_organism.tsv',
      'Tripalus',
      'Test Program',
      [
        'expected_message' => 'ChadoBuddy validateStockOrganism error, could not find an organism, but organism values were provided from the organism table:',
      ],
    ];

    // #2: The maternal parent does not exist.
    $scenarios[] = [
      'correct_header_nonexistent_maternal_parent.tsv',
      'Tripalus',
      'Test Program',
      [
        'expected_message' => 'ChadoBuddy relateStock error, could not find a stock which matched the specified object values:',
      ],
    ];

    // #3: The paternal parent does not exist.
    $scenarios[] = [
      'correct_header_nonexistent_paternal_parent.tsv',
      'Tripalus',
      'Test Program',
      [
        'expected_message' => 'ChadoBuddy relateStock error, could not find a stock which matched the specified object values:',
      ],
    ];

    return $scenarios;
  }

  /**
   * Tests the Germplasm Cross Importer run() with files that should fail.
   *
   * @param string $filename
   *   The filename of the test file used for this scenario.
   * @param string $genus
   *   The genus that gets selected in the form.
   * @param string $program_id
   *   The Program ID that gets selected in the form.
   * @param array $expected_results
   *   An array indicating the expected results with the following keys:
   *   - expected_message: the expected exception message for the scenario.
   *
   * @dataProvider provideFailingFilesForRun
   */
  #[DataProvider('provideFailingFilesForRun')]
  public function testRunWithFailingFiles(string $filename, string $genus, string $program_id, array $expected_results) {
    $file = $this->createTestFile([
      'filename' => $filename,
      'content' => [
        'file' => $filename,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/CrossImporterFiles/',
      ],
    ]);

    $run_args = [
      'genus' => $genus,
      'program_id' => $program_id,
    ];

    $file_details = ['fid' => $file->id()];

    $exception_caught = FALSE;
    $exception_message = 'NONE';
    try {
      $this->importer->createImportJob($run_args, $file_details);
      $this->importer->prepareFiles();
      $this->importer->run();
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }
    $this->assertTrue(
      $exception_caught,
      "We expected an exception to be caught for this scenario, but one wasn't thrown.",
    );
    $this->assertStringContainsString(
      $expected_results['expected_message'],
      $exception_message,
      'The Germplasm Cross Importer run() method threw an exception with a message that does not match what we expected.'
    );

  }

  /**
   * Tests the run() with pre-existing parental relationships.
   *
   * Parental relationships are manually inserted into the database before the
   * cross is imported - this should trigger an exception within the run.
   */
  public function testRunWithPreexistingParentalRelationships() {

    $filename = 'crosses_simple.tsv';
    $file = $this->createTestFile([
      'filename' => $filename,
      'content' => [
        'file' => $filename,
        'fixturepath' => $this->module_path . '/tests/src/Fixtures/CrossImporterFiles/',
      ],
    ]);

    $run_args = [
      'genus' => 'Tripalus',
      'program_id' => 'Test Program',
    ];

    $file_details = ['fid' => $file->id()];

    // Insert a stock in order to create our parental relationships with it.
    $this->chado_connection->insert('1:stock')
      ->fields([
        'organism_id' => 1,
        'name' => 'Shadow Stock',
        'dbxref_id' => 1,
        'uniquename' => 'Test Program:Shadow Stock',
        'description' => '',
        'type_id' => $this->importer->getCvtermId('progeny'),
        'is_obsolete' => 'f',
      ])
      ->execute();

    // Create the parental relationships before the progeny even exists.
    // Since we created 3 parents in setUp(), our first cross should be the 4th
    // germplasm created.
    $this->chado_connection->insert('1:stock_relationship')
      ->fields([
        'subject_id' => 4,
        'object_id' => $this->parental_stock_ids['121S'],
        'type_id' => $this->importer->getCvtermId('maternal_parent'),
      ])
      ->execute();
    $this->chado_connection->insert('1:stock_relationship')
      ->fields([
        'subject_id' => 4,
        'object_id' => $this->parental_stock_ids['122S'],
        'type_id' => $this->importer->getCvtermId('paternal_parent'),
      ])
      ->execute();

    $exception_caught = FALSE;
    $exception_message = 'NONE';
    try {
      $this->importer->createImportJob($run_args, $file_details);
      $this->importer->prepareFiles();
      $this->importer->run();
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }
    $this->assertTrue(
      $exception_caught,
      "We expected an exception to be caught for this scenario, but one wasn't thrown.",
    );
    $this->assertStringContainsString(
      $expected_results['expected_message'],
      $exception_message,
      'The Germplasm Cross Importer run() method threw an exception with a message that does not match what we expected.'
    );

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
