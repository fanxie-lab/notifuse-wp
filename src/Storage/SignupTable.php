<?php
declare( strict_types=1 );

namespace Notifuse\WP\Storage;

/**
 * Local record of signups made through this site.
 *
 * `status` mirrors Notifuse's view of the subscription; `submit_state`
 * records whether our own delivery attempt succeeded. They are separate
 * columns on purpose — conflating them makes "subscribed, but our request
 * failed" impossible to represent, and that is exactly the row an operator
 * most needs to find.
 */
class SignupTable {

	public const SCHEMA_VERSION = 1;
	public const SCHEMA_OPTION  = 'notifuse_schema_version';

	private const SORTABLE = array( 'id', 'email', 'status', 'submit_state', 'created_at', 'updated_at' );

	public function tableName(): string {
		global $wpdb;

		return $wpdb->prefix . 'notifuse_signups';
	}

	public function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->tableName();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			connection_id varchar(32) NOT NULL,
			workspace_id varchar(64) NOT NULL,
			list_id varchar(32) NOT NULL,
			email varchar(255) NOT NULL,
			email_hash char(64) NOT NULL,
			first_name varchar(255) DEFAULT NULL,
			last_name varchar(255) DEFAULT NULL,
			status varchar(20) DEFAULT NULL,
			submit_state varchar(20) NOT NULL DEFAULT 'ok',
			last_error text DEFAULT NULL,
			source_post_id bigint(20) unsigned DEFAULT NULL,
			block_instance varchar(64) DEFAULT NULL,
			payload_json longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			synced_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY connection_list_email (connection_id,list_id,email_hash),
			KEY status (status),
			KEY submit_state (submit_state),
			KEY created_at (created_at),
			KEY source_post_id (source_post_id)
		) {$collate};";

		dbDelta( $sql );

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}

	public function maybeUpgrade(): void {
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) !== self::SCHEMA_VERSION ) {
			$this->install();
		}
	}

	public static function hashEmail( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Insert, or update the existing row for this connection/list/email.
	 *
	 * @param array<string, mixed> $data
	 * @return int Row id, or 0 on failure.
	 */
	public function record( array $data ): int {
		global $wpdb;

		$email = (string) ( $data['email'] ?? '' );
		$hash  = self::hashEmail( $email );
		$now   = current_time( 'mysql', true );

		$row = array(
			'connection_id'  => (string) ( $data['connection_id'] ?? '' ),
			'workspace_id'   => (string) ( $data['workspace_id'] ?? '' ),
			'list_id'        => (string) ( $data['list_id'] ?? '' ),
			'email'          => strtolower( trim( $email ) ),
			'email_hash'     => $hash,
			'first_name'     => $this->nullableString( $data['first_name'] ?? null ),
			'last_name'      => $this->nullableString( $data['last_name'] ?? null ),
			'status'         => $this->nullableString( $data['status'] ?? null ),
			'submit_state'   => (string) ( $data['submit_state'] ?? 'ok' ),
			'last_error'     => $this->nullableString( $data['last_error'] ?? null ),
			'source_post_id' => isset( $data['source_post_id'] ) ? (int) $data['source_post_id'] : null,
			'block_instance' => $this->nullableString( $data['block_instance'] ?? null ),
			'payload_json'   => $this->nullableString( $data['payload_json'] ?? null ),
			'created_at'     => $now,
			'updated_at'     => $now,
			'synced_at'      => $this->nullableString( $data['synced_at'] ?? null ),
		);

		$columns = array_keys( $row );

		// $wpdb->prepare() has no concept of SQL NULL for %s/%d placeholders —
		// a PHP null argument is simply escaped down to an empty string. Left
		// alone that turns a nullable `status` into '' instead of NULL, which
		// would silently defeat the "failed submission" case (spec §8) this
		// schema exists to represent. So nullable columns get the literal
		// NULL keyword spliced directly into the SQL instead of a bound
		// placeholder; every other column still goes through prepare().
		$placeholders = array();
		$params       = array();
		foreach ( $row as $value ) {
			if ( null === $value ) {
				$placeholders[] = 'NULL';
			} else {
				$placeholders[] = '%s';
				$params[]       = $value;
			}
		}

		$column_sql = '`' . implode( '`, `', $columns ) . '`';

		// Everything except created_at is refreshed when the row already exists.
		// status and synced_at are COALESCEd: a re-record that does not know the
		// status (a failed delivery, or a repeat signup) must not erase what
		// Notifuse previously told us. See spec section 8.
		$preserve = array( 'status', 'synced_at' );

		$updates = array();
		foreach ( $columns as $column ) {
			if ( 'created_at' === $column ) {
				continue;
			}

			$updates[] = in_array( $column, $preserve, true )
				? "`{$column}` = COALESCE(VALUES(`{$column}`), `{$column}`)"
				: "`{$column}` = VALUES(`{$column}`)";
		}

		$sql = sprintf(
			'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
			$this->tableName(),
			$column_sql,
			implode( ', ', $placeholders ),
			implode( ', ', $updates )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$result = $wpdb->query( $wpdb->prepare( $sql, $params ) );

		if ( false === $result ) {
			// This is the last diagnostic there is. Callers only see 0, and a
			// row that fails to write here is a lead that exists nowhere at
			// all -- no dashboard entry, no last_error, nothing. Returning a
			// bare 0 and discarding $wpdb->last_error makes that unfindable.
			$this->logFailure( (string) $row['connection_id'], (string) $row['list_id'], (string) $wpdb->last_error );

			return 0;
		}

		// insert_id is 0 on a pure no-op update, so fall back to a lookup.
		if ( $wpdb->insert_id > 0 ) {
			return (int) $wpdb->insert_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$row['connection_id'],
				$row['list_id'],
				$hash
			)
		);
	}

	public function exists( string $connection_id, string $list_id, string $email ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$connection_id,
				$list_id,
				self::hashEmail( $email )
			)
		);

		return null !== $found;
	}

	/**
	 * Stored Notifuse status for a pairing, or null when we have no row.
	 *
	 * Distinct from exists(): the submit path needs to know WHICH status we
	 * last saw, because a pending contact re-submitting causes Notifuse to
	 * re-send the confirmation email rather than doing nothing.
	 */
	public function statusFor( string $connection_id, string $list_id, string $email ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$status = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT status FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$connection_id,
				$list_id,
				self::hashEmail( $email )
			)
		);

		return null === $status || '' === $status ? null : (string) $status;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . $this->tableName() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Exact row for a connection/list/email pairing, or null.
	 *
	 * Distinct from query( [ 'search' => ... ] ), which is a LIKE match and
	 * would let one address collide with another that merely contains it.
	 *
	 * @return array<string, mixed>|null
	 */
	public function findByEmail( string $connection_id, string $list_id, string $email ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$connection_id,
				$list_id,
				self::hashEmail( $email )
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<int, array<string, mixed>>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		[ $where, $params ] = $this->buildWhere( $args );

		$orderby = in_array( $args['orderby'] ?? '', self::SORTABLE, true )
			? $args['orderby']
			: 'created_at';
		$order = strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) === 'ASC' ? 'ASC' : 'DESC';

		$per_page = min( 500, max( 1, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$sql      = "SELECT * FROM {$this->tableName()} {$where} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";
		$params[] = $per_page;
		$params[] = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		[ $where, $params ] = $this->buildWhere( $args );

		$sql = "SELECT COUNT(*) FROM {$this->tableName()} {$where}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) ( array() === $params
			? $wpdb->get_var( $sql )
			: $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) );
	}

	public function updateStatus( int $id, string $status ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$this->tableName(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
				'synced_at'  => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		return is_int( $result ) && $result > 0;
	}

	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->delete( $this->tableName(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function buildWhere( array $args ): array {
		global $wpdb;

		$clauses = array();
		$params  = array();

		foreach ( array( 'connection_id', 'list_id', 'status', 'submit_state' ) as $column ) {
			if ( ! empty( $args[ $column ] ) ) {
				$clauses[] = "`{$column}` = %s";
				$params[]  = (string) $args[ $column ];
			}
		}

		if ( ! empty( $args['search'] ) ) {
			$clauses[] = '`email` LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}

		return array(
			array() === $clauses ? '' : 'WHERE ' . implode( ' AND ', $clauses ),
			$params,
		);
	}

	/**
	 * Report a failed insert.
	 *
	 * The email is deliberately never included: this table exists precisely
	 * because that address is personal data, and error logs are routinely
	 * world-readable on shared hosting. The connection and list are enough to
	 * find the cause.
	 */
	private function logFailure( string $connection_id, string $list_id, string $error ): void {
		/**
		 * Fires when a signup row could not be written to the local table.
		 *
		 * This is the lead-loss path, and it is quiet by design everywhere
		 * else: callers only ever see 0, and a row that fails here exists
		 * nowhere at all — no dashboard entry, no last_error. The error_log
		 * below only speaks when WP_DEBUG is on, so a production site that
		 * wants to be told about lost leads should hook this instead.
		 *
		 * @param string $error         Database error, if the driver reported one.
		 * @param string $connection_id Connection the signup belonged to.
		 * @param string $list_id       List the signup was for.
		 */
		do_action( 'notifuse_signup_write_failed', $error, $connection_id, $list_id );

		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			sprintf(
				'[notifuse-wp] could not write signup row connection=%s list=%s: %s',
				$connection_id,
				$list_id,
				'' !== $error ? $error : 'unknown database error'
			)
		);
	}

	private function nullableString( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
