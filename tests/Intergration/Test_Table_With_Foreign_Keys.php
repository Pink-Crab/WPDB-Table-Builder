<?php

declare(strict_types=1);

/**
 * Tests a table with a foreign key, created and then upgraded.
 *
 * @author Glynn Quelch <glynn.quelch@gmail.com>
 * @license http://www.opensource.org/licenses/mit-license.html  MIT License
 * @package PinkCrab\WPDB_Table_Builder
 */

namespace PinkCrab\Table_Builder\Tests;

use WP_UnitTestCase;
use PinkCrab\Table_Builder\Schema;
use PinkCrab\Table_Builder\Builder;
use PinkCrab\Table_Builder\Exception\Engine_Exception;
use PinkCrab\Table_Builder\Engines\WPDB_DB_Delta\DB_Delta_Engine;

class Test_Table_With_Foreign_Keys extends WP_UnitTestCase {

	/**
	 * WPDB
	 *
	 * @var \wpdb
	 */
	protected $wpdb;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->wpdb = $wpdb;

		// Foreign keys need real tables, not temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->drop_tables();
	}

	public function tearDown(): void {
		$this->drop_tables();
		parent::tearDown();
	}

	/** Drops the child table, then the parent. */
	protected function drop_tables(): void {
		$this->wpdb->query( 'DROP TABLE IF EXISTS tb_fk_child;' );
		$this->wpdb->query( 'DROP TABLE IF EXISTS tb_fk_parent;' );
	}

	/** The parent table schema. */
	protected function parent_schema(): Schema {
		return new Schema(
			'tb_fk_parent',
			function ( Schema $schema ): void {
				$schema->column( 'id' )->unsigned_int( 11 )->auto_increment();
				$schema->index( 'id' )->primary();
			}
		);
	}

	/** The child table schema, with a foreign key to the reference table if one is passed, and any extra varchar columns. */
	protected function child_schema( ?string $reference_table = 'tb_fk_parent', string ...$extra_columns ): Schema {
		return new Schema(
			'tb_fk_child',
			function ( Schema $schema ) use ( $reference_table, $extra_columns ): void {
				$schema->column( 'id' )->unsigned_int( 11 )->auto_increment();
				$schema->column( 'parent_id' )->unsigned_int( 11 );
				foreach ( $extra_columns as $extra_column ) {
					$schema->column( $extra_column )->varchar( 16 )->nullable();
				}
				$schema->index( 'id' )->primary();
				if ( null !== $reference_table ) {
					$schema->foreign_key( 'parent_id', 'fk_child_parent' )
						->reference( $reference_table, 'id' )
						->on_delete( 'CASCADE' );
				}
			}
		);
	}

	/**
	 * The foreign keys the database holds for a table.
	 *
	 * @return array<object>
	 */
	protected function foreign_keys_in_database( string $table ): array {
		return $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
				FROM information_schema.KEY_COLUMN_USAGE
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND REFERENCED_TABLE_NAME IS NOT NULL',
				$table
			)
		);
	}

	/**
	 * The column names the database holds for a table.
	 *
	 * @return array<string>
	 */
	protected function columns_in_database( string $table ): array {
		return array_map( 'strtolower', $this->wpdb->get_col( "SHOW COLUMNS FROM {$table};" ) );
	}

	/** @testdox It should be possible to create a table with a foreign key. */
	public function test_can_create_table_with_foreign_key(): void {
		$builder = new Builder( new DB_Delta_Engine( $this->wpdb ) );
		$builder->create_table( $this->parent_schema() );
		$builder->create_table( $this->child_schema() );

		$foreign_keys = $this->foreign_keys_in_database( 'tb_fk_child' );
		$this->assertCount( 1, $foreign_keys );
		$this->assertEquals( 'parent_id', $foreign_keys[0]->COLUMN_NAME );
		$this->assertEquals( 'tb_fk_parent', $foreign_keys[0]->REFERENCED_TABLE_NAME );
		$this->assertEquals( 'id', $foreign_keys[0]->REFERENCED_COLUMN_NAME );
	}

	/** @testdox It should be possible to add a column to an existing table which has a foreign key, without the foreign key being read as a column or added twice. */
	public function test_can_upgrade_table_with_foreign_key(): void {
		$builder = new Builder( new DB_Delta_Engine( $this->wpdb ) );
		$builder->create_table( $this->parent_schema() );
		$builder->create_table( $this->child_schema() );

		// Run again with one more column.
		$this->assertTrue( $builder->create_table( $this->child_schema( 'tb_fk_parent', 'note' ) ) );
		$this->assertSame( '', $this->wpdb->last_error );

		$columns = $this->columns_in_database( 'tb_fk_child' );
		$this->assertContains( 'note', $columns );
		$this->assertNotContains( 'foreign', $columns );
		$this->assertCount( 3, $columns );

		$this->assertCount( 1, $this->foreign_keys_in_database( 'tb_fk_child' ) );
	}

	/** @testdox It should be possible to add a foreign key to an existing table, and running the same schema again should not add it twice. */
	public function test_can_add_foreign_key_to_existing_table(): void {
		$builder = new Builder( new DB_Delta_Engine( $this->wpdb ) );
		$builder->create_table( $this->parent_schema() );
		$builder->create_table( $this->child_schema( null ) );
		$this->assertCount( 0, $this->foreign_keys_in_database( 'tb_fk_child' ) );

		// Run again with the foreign key, twice.
		$this->assertTrue( $builder->create_table( $this->child_schema() ) );
		$this->assertTrue( $builder->create_table( $this->child_schema() ) );

		$foreign_keys = $this->foreign_keys_in_database( 'tb_fk_child' );
		$this->assertCount( 1, $foreign_keys );
		$this->assertEquals( 'parent_id', $foreign_keys[0]->COLUMN_NAME );
		$this->assertEquals( 'tb_fk_parent', $foreign_keys[0]->REFERENCED_TABLE_NAME );
		$this->assertEquals( 'id', $foreign_keys[0]->REFERENCED_COLUMN_NAME );
		$this->assertCount( 2, $this->columns_in_database( 'tb_fk_child' ) );
	}

	/** @testdox When a foreign key can not be added to an existing table, an exception should be thrown. */
	public function test_throws_if_foreign_key_can_not_be_added_to_existing_table(): void {
		$builder = new Builder( new DB_Delta_Engine( $this->wpdb ) );
		$builder->create_table( $this->child_schema( null ) );

		$this->expectException( Engine_Exception::class );
		$this->expectExceptionCode( 101 );
		$builder->create_table( $this->child_schema( 'tb_fk_missing' ) );
	}
}
