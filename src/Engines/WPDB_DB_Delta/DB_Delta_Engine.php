<?php

declare(strict_types=1);

/**
 * WPDB DB_Delta table builder.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS
 * "AS IS" AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT
 * LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR
 * A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT
 * OWNER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL,
 * SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT
 * LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE,
 * DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY
 * THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT
 * (INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE
 * OF THIS SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 *
 * @since 0.3.0
 * @author Glynn Quelch <glynn.quelch@gmail.com>
 * @license http://www.opensource.org/licenses/mit-license.html  MIT License
 * @package PinkCrab\Table_Builder
 */

namespace PinkCrab\Table_Builder\Engines\WPDB_DB_Delta;

use PinkCrab\Table_Builder\Schema;
use PinkCrab\Table_Builder\Engines\Engine;
use PinkCrab\Table_Builder\Exception\Engine_Exception;
use PinkCrab\Table_Builder\Engines\WPDB_DB_Delta\DB_Delta_Validator;
use PinkCrab\Table_Builder\Engines\WPDB_DB_Delta\DB_Delta_Translator;
use PinkCrab\Table_Builder\Exception\WPDB_DB_Delta\WPDB_Validator_Exception;

class DB_Delta_Engine implements Engine {

	/**
	 * The engines validator class name.
	 *
	 * @var DB_Delta_Validator
	 */
	protected $validator;

	/**
	 * The WPDB Translator for SQL
	 *
	 * @var DB_Delta_Translator
	 */
	protected $translator;

	/**
	 * Access to wpdb
	 *
	 * @var \wpdb
	 */
	protected $wpdb;


	/**
	 * Holds access to the Schema definition
	 *
	 * @var Schema
	 */
	protected $schema;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;

		// Set the translator and valiator
		$this->translator = new DB_Delta_Translator();
		$this->validator  = new DB_Delta_Validator();
	}

	/**
	 * Validate and set the schema
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return void
	 * @throws WPDB_Validator_Exception if fails validation (code 201)
	 */
	private function set_query_for_create( Schema $schema ): void {
		$this->schema = $schema;

		if ( ! $this->validator->validate( $schema ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw WPDB_Validator_Exception::failed_validation( $schema, $this->validator->get_errors() );
		}
	}

	/**
	 * Create the table based on the schema passed.
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return bool
	 * @throws WPDB_Validator_Exception if fails validation (code 201)
	 * @throws Engine_Exception If errors thrown creating table (code 101)
	 */
	public function create_table( Schema $schema ): bool {

		// Generate the query from the passed schema.
		$query = $this->create_table_query( $schema );

		// dbDelta reads a foreign key as a column on an existing table, so they are added after.
		$table_exists = $this->table_exists();
		if ( $table_exists ) {
			$query = $this->compile_create_sql_query( false );
		}

		// Include WP dbDelta.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		\ob_start();
		dbDelta( $query );
		if ( $table_exists && '' === $this->wpdb->last_error ) {
			$this->add_missing_foreign_keys();
		}
		$output = \ob_get_clean();

		// If output captured, throw.
		if ( '' !== $output ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw Engine_Exception::create_table( $schema, $output ? $output : '' );
		}

		// Throw if WPDB has errors.
		if ( '' !== $this->wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw Engine_Exception::create_table( $schema, $this->wpdb->last_error );
		}

		return true;
	}

	/**
	 * Returns the table query generated for creating a table
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return string
	 * @throws WPDB_Validator_Exception if fails validation (code 201)
	 */
	public function create_table_query( Schema $schema ): string {
		$this->set_query_for_create( $schema );
		return $this->compile_create_sql_query();
	}

	/**
	 * Validate and set the schema
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return void
	 * @throws WPDB_Validator_Exception If fails schema validation (code 201)
	 */
	private function set_query_for_drop( Schema $schema ): void {
		$this->schema = $schema;

		if ( ! $this->validator->validate( $schema ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw WPDB_Validator_Exception::failed_validation( $schema, $this->validator->get_errors() );
		}
	}

	/**
	 * Drops the table
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return bool
	 * @throws WPDB_Validator_Exception If fails schema validation (code 201)
	 * @throws Engine_Exception If error thrown dropping table. (code 102)
	 */
	public function drop_table( Schema $schema ): bool {

		$query = $this->drop_table_query( $schema );

		\ob_start();
		$this->wpdb->get_results( $query ); // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$output = \ob_get_clean();

		// If output captured, throw.
		if ( '' !== $output ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw Engine_Exception::drop_table( $schema, $output ? $output : '' );
		}

		// Throw if WPDB has errors.
		if ( '' !== $this->wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception payload, not direct output.
			throw Engine_Exception::drop_table( $schema, $this->wpdb->last_error );
		}

		return true;
	}

	/**
	 * Returns the query for dropping the curren table.
	 *
	 * @param \PinkCrab\Table_Builder\Schema $schema
	 * @return string
	 * @throws WPDB_Validator_Exception If fails schema validation (code 201)
	 */
	public function drop_table_query( Schema $schema ): string {
		$this->set_query_for_drop( $schema );
		return "DROP TABLE IF EXISTS {$this->schema->get_table_name()};";
	}

	/**
	 * Compiles the SQL query used to create a table.
	 *
	 * @param bool $with_foreign_keys
	 * @return string
	 */
	protected function compile_create_sql_query( bool $with_foreign_keys = true ): string {

		// Compile query partials.
		$table   = $this->schema->get_table_name();
		$body    = join(
			',' . PHP_EOL,
			array_merge(
				$this->translator->translate_columns( $this->schema ),
				$this->translator->translate_indexes( $this->schema, $with_foreign_keys )
			)
		);
		$collate = $this->wpdb->collate;

		return <<<SQL
CREATE TABLE $table (
$body ) COLLATE $collate
SQL;
	}

	/**
	 * Checks if the table exists, the same way dbDelta does.
	 *
	 * @return bool
	 */
	protected function table_exists(): bool {
		$suppress = $this->wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name can not be a placeholder.
		$columns = $this->wpdb->get_results( "DESCRIBE {$this->schema->get_table_name()};" );
		$this->wpdb->suppress_errors( $suppress );

		return ! empty( $columns );
	}

	/**
	 * Adds any foreign key in the schema that the existing table does not have.
	 *
	 * @return void
	 */
	protected function add_missing_foreign_keys(): void {
		$table = $this->schema->get_table_name();

		// Existing keys as column|reference table|reference column.
		$existing = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT LOWER(CONCAT(COLUMN_NAME, '|', REFERENCED_TABLE_NAME, '|', REFERENCED_COLUMN_NAME))
				FROM information_schema.KEY_COLUMN_USAGE
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND REFERENCED_TABLE_NAME IS NOT NULL",
				$table
			)
		);

		$queries = $this->translator->translate_foreign_keys( $this->schema );

		foreach ( $this->schema->get_foreign_keys() as $key => $foreign_key ) {
			$signature = \strtolower( "{$foreign_key->get_column()}|{$foreign_key->get_reference_table()}|{$foreign_key->get_reference_column()}" );
			if ( in_array( $signature, $existing, true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name can not be a placeholder.
			$this->wpdb->query( "ALTER TABLE {$table} ADD {$queries[ $key ]}" );

			// Stop so the error is not cleared by the next query.
			if ( '' !== $this->wpdb->last_error ) {
				return;
			}
		}
	}
}
