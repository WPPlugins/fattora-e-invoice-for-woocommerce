<?php
/**
 * Document log table.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores every generated document and its ETA status.
 */
class ETA_EW_Log {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'eta_ew_documents';
	}

	/**
	 * Create or upgrade the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			doc_type varchar(20) NOT NULL DEFAULT 'invoice',
			internal_id varchar(64) NOT NULL DEFAULT '',
			uuid varchar(64) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			environment varchar(20) NOT NULL DEFAULT 'preprod',
			submission_uuid varchar(64) NOT NULL DEFAULT '',
			long_id varchar(200) NOT NULL DEFAULT '',
			payload longtext NULL,
			response longtext NULL,
			error text NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY status (status),
			KEY uuid (uuid)
		) {$collate};";

		dbDelta( $sql );
		update_option( 'eta_ew_db_version', ETA_EW_DB_VERSION );
	}

	/**
	 * Insert a document row.
	 *
	 * @param array $data Row data.
	 * @return int Row ID, 0 on failure.
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$row  = wp_parse_args(
			$data,
			array(
				'order_id'        => 0,
				'doc_type'        => 'invoice',
				'internal_id'     => '',
				'uuid'            => '',
				'status'          => 'draft',
				'environment'     => 'preprod',
				'submission_uuid' => '',
				'long_id'         => '',
				'payload'         => '',
				'response'        => '',
				'error'           => '',
				'attempts'        => 0,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		$result = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $result ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a row.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Fields to change.
	 * @return void
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Fetch one row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $row ? $row : null;
	}

	/**
	 * Latest row for an order.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $doc_type Document type.
	 * @return array|null
	 */
	public static function for_order( $order_id, $doc_type = 'invoice' ) {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE order_id = %d AND doc_type = %s ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
				(int) $order_id,
				$doc_type
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Page through the log.
	 *
	 * @param array $args Query arguments.
	 * @return array{rows:array,total:int}
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$args   = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'doc_type' => '',
				'page'     => 1,
				'per_page' => 20,
			)
		);
		$where  = array( '1=1' );
		$params = array();
		if ( '' !== $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( '' !== $args['doc_type'] ) {
			$where[]  = 'doc_type = %s';
			$params[] = $args['doc_type'];
		}
		$where_sql = implode( ' AND ', $where );
		$per_page  = max( 1, (int) $args['per_page'] );
		$offset    = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		$count_sql = 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$where_sql}"; // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$list_sql = 'SELECT * FROM ' . self::table() . " WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Rows waiting to be submitted.
	 *
	 * @param int $limit Maximum rows.
	 * @return array
	 */
	public static function queued( $limit = 10 ) {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'queued' ORDER BY id ASC LIMIT %d", (int) $limit ), // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
			ARRAY_A
		);
		return $rows ? $rows : array();
	}
}
