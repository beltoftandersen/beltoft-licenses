<?php
/**
 * License and activation storage.
 *
 * @package BeltoftLicenses
 */

namespace BeltoftLicenses;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes licenses and their site activations.
 *
 * Licenses are returned as arrays with typed values. Dates are stored in UTC as MySQL datetimes.
 */
final class Licenses {

	/**
	 * Whether the last find_by_key() read failed in the database.
	 *
	 * @var bool
	 */
	private static $lookup_failed = false;

	/**
	 * How often a meta update reads and merges again when another write landed in between.
	 */
	private const META_TRIES = 10;


	public const STATUS_ACTIVE    = 'active';
	public const STATUS_EXPIRED   = 'expired';
	public const STATUS_REVOKED   = 'revoked';
	public const STATUS_SUSPENDED = 'suspended';

	public const STATUSES = array( self::STATUS_ACTIVE, self::STATUS_EXPIRED, self::STATUS_REVOKED, self::STATUS_SUSPENDED );

	/**
	 * Creates a license. A key is generated unless one is given; a generated key that collides
	 * with an existing one is regenerated.
	 *
	 * An `issue_key` marks what the license was issued for (an order item's unit, a subscription
	 * item's unit). It is unique: a second license with the same marker is refused and null is
	 * returned, so find_by_issue_key() then gives the one that already exists.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return array<string, mixed>|null The new license, or null on failure.
	 */
	public static function create( array $data ): ?array {
		global $wpdb;

		$now  = gmdate( 'Y-m-d H:i:s' );
		$row  = array(
			'license_key'     => isset( $data['license_key'] ) ? Key::normalize( $data['license_key'] ) : '',
			'status'          => in_array( $data['status'] ?? '', self::STATUSES, true ) ? $data['status'] : self::STATUS_ACTIVE,
			'max_activations' => isset( $data['max_activations'] ) ? max( 0, (int) $data['max_activations'] ) : 1,
			'expires_at'      => self::to_db_date( $data['expires_at'] ?? null ),
			'product_slug'    => sanitize_title( (string) ( $data['product_slug'] ?? '' ) ),
			'user_id'         => isset( $data['user_id'] ) ? (int) $data['user_id'] : null,
			'email'           => sanitize_email( (string) ( $data['email'] ?? '' ) ),
			'product_id'      => isset( $data['product_id'] ) ? (int) $data['product_id'] : null,
			'variation_id'    => isset( $data['variation_id'] ) ? (int) $data['variation_id'] : null,
			'order_id'        => isset( $data['order_id'] ) ? (int) $data['order_id'] : null,
			'subscription_id' => isset( $data['subscription_id'] ) ? (int) $data['subscription_id'] : null,
			'source'          => sanitize_key( (string) ( $data['source'] ?? 'manual' ) ),
			'external_id'     => isset( $data['external_id'] ) ? (string) $data['external_id'] : null,
			'issue_key'       => isset( $data['issue_key'] ) && '' !== (string) $data['issue_key'] ? substr( (string) $data['issue_key'], 0, 64 ) : null,
			'created_at'      => $now,
			'updated_at'      => $now,
		);

		// Only sent when given, so a schema 3 table (upgrade not done yet) still accepts every create.
		if ( null === $row['issue_key'] ) {
			unset( $row['issue_key'] );
		}

		$generate = '' === $row['license_key'];

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			if ( $generate ) {
				$row['license_key'] = Key::generate();
			}

			// A duplicate key is an expected outcome here, not an error to print.
			$suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
			$inserted = $wpdb->insert( Install::tables()['licenses'], $row );
			$wpdb->suppress_errors( $suppress );

			if ( false !== $inserted ) {
				$license = self::find( (int) $wpdb->insert_id );

				if ( $license ) {
					do_action( 'beltoft_licenses_license_created', $license );
				}

				return $license;
			}

			if ( ! $generate || ( isset( $row['issue_key'] ) && self::find_by_issue_key( $row['issue_key'] ) ) ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * The markers that start with a prefix, e.g. every unit of one subscription item.
	 *
	 * @param string $prefix Marker prefix.
	 * @return array<int, string>
	 */
	public static function issue_keys( string $prefix ): array {
		global $wpdb;

		$table = Install::tables()['licenses'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT issue_key FROM %i WHERE issue_key LIKE %s', $table, $wpdb->esc_like( $prefix ) . '%' ) ) );
	}

	/**
	 * The license issued for a marker (see create()).
	 *
	 * @param string $issue_key Marker.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_issue_key( string $issue_key ): ?array {
		global $wpdb;

		$table = Install::tables()['licenses'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE issue_key = %s', $table, $issue_key ), ARRAY_A );

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * A license by ID.
	 *
	 * @param int $id License ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;

		$table = Install::tables()['licenses'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, read once per request.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * A license by key. The key is normalised first.
	 *
	 * @param mixed $key Raw key.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_key( $key ): ?array {
		global $wpdb;

		self::$lookup_failed = false;
		$key                 = Key::normalize( $key );

		if ( '' === $key ) {
			return null;
		}

		$table = Install::tables()['licenses'];
		// Cleared so that an error seen after the query is this query's own.
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, read once per request.
		$row                = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE license_key = %s', $table, $key ), ARRAY_A );
		self::$lookup_failed = ! $row && '' !== (string) $wpdb->last_error;

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Did the last find_by_key() fail because of a database error (not because there is no such key)?
	 */
	public static function lookup_failed(): bool {
		return self::$lookup_failed;
	}

	/**
	 * Licenses matching one column, oldest first.
	 *
	 * @param string     $column order_id, subscription_id, user_id or email.
	 * @param int|string $value  Value.
	 * @return array<int, array<string, mixed>>
	 */
	public static function where( string $column, $value ): array {
		global $wpdb;

		if ( ! in_array( $column, array( 'order_id', 'subscription_id', 'user_id', 'email' ), true ) ) {
			return array();
		}

		$table = Install::tables()['licenses'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s ORDER BY id ASC', $table, $column, (string) $value ), ARRAY_A );

		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Who holds a license of a product, of any status: the user ID and email of each license, in one query.
	 *
	 * @param string $product_slug Product slug.
	 * @return array<int, array{user_id: int, email: string}>
	 */
	public static function product_holders( string $product_slug ): array {
		global $wpdb;

		if ( '' === $product_slug ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, email FROM %i WHERE product_slug = %s ORDER BY id DESC', Install::tables()['licenses'], $product_slug ), ARRAY_A );

		return array_map(
			static function ( $row ) {
				return array(
					'user_id' => (int) $row['user_id'],
					'email'   => (string) $row['email'],
				);
			},
			$rows
		);
	}

	/**
	 * Licenses for the admin list: filtered, searched and paged, newest first.
	 *
	 * The search matches part of a key, an email address or a site.
	 *
	 * @param array{status?:string, product_slug?:string, search?:string, per_page?:int, page?:int} $args Filters.
	 * @return array{0: array<int, array<string, mixed>>, 1: int} Licenses and the total matching.
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

		$t      = Install::tables();
		$where  = array( '1=1' );
		$params = array( $t['licenses'] );

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['product_slug'] ) ) {
			$where[]  = 'product_slug = %s';
			$params[] = (string) $args['product_slug'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( trim( (string) $args['search'] ) ) . '%';
			$where[]  = '(license_key LIKE %s OR email LIKE %s OR id IN (SELECT license_id FROM %i WHERE domain LIKE %s))';
			$params[] = $like;
			$params[] = $like;
			$params[] = $t['activations'];
			$params[] = $like;
		}

		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		$sql_from = 'FROM %i WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table; $sql_from holds only fixed SQL and placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $sql_from", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * $sql_from ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		return array( array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() ), $total );
	}

	/**
	 * A customer's existing license for a piece of software, for a free plan to claim once. It is
	 * the signed-in customer's own (by user ID), or, for a guest, a license with no user ID and
	 * the same email. A license linked to an account is never matched by email, and a signed-in
	 * customer never takes a guest license by email: an email typed at checkout proves nothing.
	 *
	 * @param string $slug    Software slug.
	 * @param int    $user_id User ID, or 0 for a guest.
	 * @param string $email   Email (used for guests only).
	 * @return array<string, mixed>|null
	 */
	public static function find_for_customer( string $slug, int $user_id, string $email ): ?array {
		if ( $user_id ) {
			$candidates = self::where( 'user_id', $user_id );
		} elseif ( '' !== $email ) {
			$candidates = array_filter(
				self::where( 'email', sanitize_email( $email ) ),
				static fn( array $license ): bool => null === $license['user_id']
			);
		} else {
			$candidates = array();
		}

		foreach ( $candidates as $license ) {
			if ( $license['product_slug'] === $slug && self::STATUS_REVOKED !== $license['status'] ) {
				return $license;
			}
		}

		return null;
	}

	/**
	 * May an order show this license's key? True when the license is the customer's own: its user
	 * is the order's customer, or neither has an account and the emails match. A license that
	 * carries this order's ID was issued or assigned for the order itself (by the lifecycle, a
	 * subscription's take-over, or staff), never by an email match, so it qualifies too; a free
	 * plan that reuses a license leaves that license's own order ID alone.
	 *
	 * @param array<string, mixed> $license License.
	 * @param \WC_Order            $order   Order.
	 */
	public static function belongs_to_order_customer( array $license, \WC_Order $order ): bool {
		if ( (int) $license['order_id'] && (int) $license['order_id'] === (int) $order->get_id() ) {
			return true;
		}

		$customer = (int) $order->get_customer_id();
		$owner    = null === $license['user_id'] ? 0 : (int) $license['user_id'];

		if ( $owner ) {
			return $owner === $customer;
		}

		$email = strtolower( trim( (string) $order->get_billing_email() ) );

		return ! $customer && '' !== $email && strtolower( trim( (string) $license['email'] ) ) === $email;
	}

	/**
	 * Updates columns of one license.
	 *
	 * @param int                  $id   License ID.
	 * @param array<string, mixed> $data Columns to change.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		$before  = self::find( $id );
		$allowed = array( 'status', 'max_activations', 'expires_at', 'product_slug', 'user_id', 'email', 'product_id', 'variation_id', 'order_id', 'subscription_id', 'source' );
		$row     = array_intersect_key( $data, array_flip( $allowed ) );

		if ( ! $before || ! $row ) {
			return false;
		}

		if ( array_key_exists( 'source', $row ) ) {
			$row['source'] = sanitize_key( (string) $row['source'] );
		}

		if ( array_key_exists( 'expires_at', $row ) ) {
			$row['expires_at'] = self::to_db_date( $row['expires_at'] );
		}

		if ( isset( $row['status'] ) && ! in_array( $row['status'], self::STATUSES, true ) ) {
			return false;
		}

		$row['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
		$ok    = false !== $wpdb->update( Install::tables()['licenses'], $row, array( 'id' => $id ) );
		$after = self::find( $id );

		if ( $ok && $after ) {
			if ( $before['status'] !== $after['status'] ) {
				do_action( 'beltoft_licenses_status_changed', $after, $before['status'] );
			}
			if ( $before['expires_at'] !== $after['expires_at'] ) {
				do_action( 'beltoft_licenses_expiry_changed', $after, $before['expires_at'] );
			}

			$changed = array_values( array_filter( $allowed, static fn( $column ) => array_key_exists( $column, $row ) && $before[ $column ] !== $after[ $column ] ) );

			if ( $changed ) {
				/**
				 * Fires once after a license update that changed at least one column.
				 *
				 * @param array<string, mixed> $after   The license after the update.
				 * @param array<string, mixed> $before  The license before the update.
				 * @param string[]             $changed Names of the changed columns, never updated_at.
				 */
				do_action( 'beltoft_licenses_license_updated', $after, $before, $changed );
			}
		}

		return $ok;
	}

	/**
	 * The status that applies right now: an active license past its expiry is expired,
	 * whether or not the daily job has run yet.
	 *
	 * @param array<string, mixed> $license License.
	 */
	public static function effective_status( array $license ): string {
		if ( self::STATUS_ACTIVE === $license['status'] && self::is_past( $license['expires_at'] ) ) {
			return self::STATUS_EXPIRED;
		}

		return $license['status'];
	}

	/**
	 * Is the license's expiry date in the past?
	 *
	 * @param string|null $expires_at MySQL datetime in UTC, or null.
	 */
	public static function is_past( ?string $expires_at ): bool {
		// The expiry second itself counts as past: a license that expires "now" is not active for that second.
		return null !== $expires_at && strtotime( $expires_at . ' UTC' ) <= time();
	}

	/**
	 * Live activations of a license.
	 *
	 * @param int         $license_id License ID.
	 * @param string|null $kind       Only this kind ('site' for licensed sites); null for every kind.
	 * @return array<int, array<string, mixed>>
	 */
	public static function live_activations( int $license_id, ?string $kind = null ): array {
		global $wpdb;

		$table = Install::tables()['activations'];
		if ( null === $kind ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE license_id = %d AND deactivated_at IS NULL ORDER BY activated_at ASC, id ASC', $table, $license_id ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE license_id = %d AND kind = %s AND deactivated_at IS NULL ORDER BY activated_at ASC, id ASC', $table, $license_id, $kind ), ARRAY_A );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Is the license live on this site? The domain must already be normalised. Only sites count,
	 * not other kinds of activation.
	 *
	 * @param int    $license_id License ID.
	 * @param string $domain     Normalised domain.
	 */
	public static function is_live_on( int $license_id, string $domain ): bool {
		global $wpdb;

		$table = Install::tables()['activations'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE license_id = %d AND kind = %s AND live_domain = %s', $table, $license_id, 'site', $domain ) );
	}

	/**
	 * Activates a license on a domain.
	 *
	 * The order of checks, and the messages, are those of the license backend this plugin can
	 * stand in for, because plugins in the field show them to their users.
	 *
	 * @param array<string, mixed> $license License.
	 * @param string               $domain  Normalised domain.
	 * @return array{success:bool, message:string, code:string}
	 */
	public static function activate( array $license, string $domain ): array {
		return self::with_activation_lock(
			$license,
			static function () use ( $license, $domain ) {
				return self::activate_locked( $license, $domain );
			}
		);
	}

	/**
	 * Runs a gate-then-insert step under one named lock per license, so two requests at once
	 * cannot both pass the activation limit.
	 *
	 * @param array<string, mixed> $license  License.
	 * @param callable             $callback Work to do.
	 * @return array<string, mixed>
	 */
	private static function with_activation_lock( array $license, callable $callback ): array {
		list( $locked, $result ) = Locks::with( Locks::name( 'act', (int) $license['id'] ), Locks::wait(), $callback );

		if ( ! $locked ) {
			return array(
				'success' => false,
				'code'    => 'error',
				'message' => 'Another activation is running, try again',
			);
		}

		return $result;
	}

	/**
	 * Body of activate(), run under the license's activation lock.
	 *
	 * @param array<string, mixed> $license License.
	 * @param string               $domain  Normalised domain.
	 * @return array{success:bool, message:string, code:string}
	 */
	private static function activate_locked( array $license, string $domain ): array {
		global $wpdb;

		if ( strlen( $domain ) > 190 ) {
			// The live key holds the first 191 characters; a longer name would be cut and never match again.
			return array(
				'success' => false,
				'code'    => 'invalid_domain',
				'message' => 'domain is too long',
			);
		}

		$refused = self::gate( $license, self::is_live_on( (int) $license['id'], $domain ), 'Domain already activated' );

		if ( $refused ) {
			return $refused;
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
		$inserted = $wpdb->insert(
			Install::tables()['activations'],
			array(
				'license_id'   => (int) $license['id'],
				'kind'         => 'site',
				'domain'       => $domain,
				'live_domain'  => $domain,
				'activated_at' => $now,
			)
		);
		$wpdb->suppress_errors( $suppress );

		// Two requests for the same site at once: the unique key stops the second, which then
		// counts as already active. Any other failure stored nothing and is an error.
		if ( false === $inserted ) {
			if ( ! self::is_live_on( (int) $license['id'], $domain ) ) {
				return array(
					'success' => false,
					'code'    => 'error',
					'message' => 'The activation could not be stored, try again',
				);
			}

			return array(
				'success' => true,
				'code'    => 'already_active',
				'message' => 'Domain already activated',
			);
		}

		$id = (int) $wpdb->insert_id;

		do_action(
			'beltoft_licenses_activated',
			$license,
			$domain,
			self::activation_or(
				$id,
				array(
					'id'           => $id,
					'license_id'   => (int) $license['id'],
					'kind'         => 'site',
					'domain'       => $domain,
					'live_domain'  => $domain,
					'activated_at' => $now,
				)
			)
		);

		return array(
			'success' => true,
			'code'    => 'activated',
			'message' => 'Activation successful',
		);
	}

	/**
	 * Deactivates a license on a domain, keeping the row as history.
	 *
	 * @param array<string, mixed> $license License.
	 * @param string               $domain  Normalised domain.
	 * @return array{success:bool, message:string, code:string}
	 */
	public static function deactivate( array $license, string $domain ): array {
		global $wpdb;

		$row = self::live_row( (int) $license['id'], 'site', $domain );
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
		$changed = $row ? $wpdb->update(
			Install::tables()['activations'],
			array(
				'deactivated_at' => $now,
				'live_domain'    => null,
			),
			array(
				'id'          => (int) $row['id'],
				'live_domain' => $domain,
			)
		) : 0;

		if ( ! $changed ) {
			return array(
				'success' => false,
				'code'    => 'not_activated',
				'message' => 'No active activation found for this domain',
			);
		}

		do_action( 'beltoft_licenses_deactivated', $license, $domain, self::activation_or( (int) $row['id'], self::closed( $row, $now ) ) );

		return array(
			'success' => true,
			'code'    => 'deactivated',
			'message' => 'Deactivation successful',
		);
	}

	/**
	 * Adds a live resource (a VM, a service account) to a license as an activation of another kind.
	 *
	 * The status, expiry and limit rules, and their messages, are those of activate(). The
	 * identifier is stored as the row's domain, so it is live while that is set.
	 *
	 * @param array<string, mixed> $license    License.
	 * @param string               $kind       Kind, such as 'vm'. Not 'site'.
	 * @param string               $identifier Resource identifier, unique within the license and kind.
	 * @param array<string, mixed> $meta       Stored with the row as JSON.
	 * @return array{success:bool, message:string, code:string, activation_id?:int}
	 */
	public static function add_resource( array $license, string $kind, string $identifier, array $meta = array() ): array {
		if ( ! self::valid_resource( $kind, $identifier ) ) {
			return array(
				'success' => false,
				'code'    => 'invalid',
				'message' => 'Invalid kind or identifier',
			);
		}

		return self::with_activation_lock(
			$license,
			static function () use ( $license, $kind, $identifier, $meta ) {
				return self::add_resource_locked( $license, $kind, $identifier, $meta );
			}
		);
	}

	/**
	 * Body of add_resource(), run under the license's activation lock.
	 *
	 * @param array<string, mixed> $license    License.
	 * @param string               $kind       Kind.
	 * @param string               $identifier Resource identifier.
	 * @param array<string, mixed> $meta       Meta.
	 * @return array{success:bool, message:string, code:string, activation_id?:int}
	 */
	private static function add_resource_locked( array $license, string $kind, string $identifier, array $meta ): array {
		global $wpdb;

		$live    = self::live_row( (int) $license['id'], $kind, $identifier );
		$refused = self::gate( $license, null !== $live, 'Resource already active' );

		if ( $refused ) {
			if ( $live ) {
				$refused['activation_id'] = (int) $live['id'];
			}

			return $refused;
		}

		$row = array(
			'license_id'   => (int) $license['id'],
			'kind'         => $kind,
			'domain'       => $identifier,
			'live_domain'  => $identifier,
			'meta'         => $meta ? wp_json_encode( $meta ) : null,
			'activated_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
		$inserted = $wpdb->insert( Install::tables()['activations'], $row );
		$wpdb->suppress_errors( $suppress );

		if ( false === $inserted ) {
			$live = self::live_row( (int) $license['id'], $kind, $identifier );

			// Any other failure: nothing was stored.
			if ( ! $live ) {
				return array(
					'success' => false,
					'code'    => 'error',
					'message' => 'Resource could not be stored',
				);
			}

			// Two requests for the same resource at once: the unique key stopped the second.
			return array(
				'success'       => true,
				'code'          => 'already_active',
				'message'       => 'Resource already active',
				'activation_id' => (int) $live['id'],
			);
		}

		$id = (int) $wpdb->insert_id;

		do_action( 'beltoft_licenses_activated', $license, $identifier, self::activation_or( $id, array( 'id' => $id ) + $row ) );

		return array(
			'success'       => true,
			'code'          => 'activated',
			'message'       => 'Activation successful',
			'activation_id' => $id,
		);
	}

	/**
	 * Closes a resource, keeping the row as history.
	 *
	 * @param array<string, mixed> $license    License.
	 * @param string               $kind       Kind.
	 * @param string               $identifier Resource identifier.
	 * @return bool False when no such live resource exists.
	 */
	public static function close_resource( array $license, string $kind, string $identifier ): bool {
		global $wpdb;

		if ( ! self::valid_resource( $kind, $identifier ) ) {
			return false;
		}

		$row = self::live_row( (int) $license['id'], $kind, $identifier );

		if ( ! $row ) {
			return false;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write to a custom table; nothing to cache.
		$changed = $wpdb->update(
			Install::tables()['activations'],
			array(
				'deactivated_at' => $now,
				'live_domain'    => null,
			),
			array(
				'id'          => (int) $row['id'],
				'live_domain' => $identifier,
			)
		);

		if ( ! $changed ) {
			return false;
		}

		do_action( 'beltoft_licenses_deactivated', $license, $identifier, self::activation_or( (int) $row['id'], self::closed( $row, $now ) ) );

		return true;
	}

	/**
	 * Merges values into a row's meta and stamps updated_at.
	 *
	 * The write is a compare and swap: it only lands on the meta it was merged with. When another request wrote the
	 * row in between, the meta is read again and merged again, so two writers of different keys never undo each other.
	 *
	 * @param int                  $activation_id Activation ID.
	 * @param array<string, mixed> $meta          Values to merge over the stored ones.
	 */
	public static function update_resource_meta( int $activation_id, array $meta ): bool {
		global $wpdb;

		$table = Install::tables()['activations'];

		for ( $try = 0; $try < self::META_TRIES; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
			$stored = $wpdb->get_row( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', $table, $activation_id ), ARRAY_A );

			if ( ! $stored ) {
				return false;
			}

			$merged = array_merge( self::decode_meta( $stored )['meta'], $meta );
			$json   = $merged ? wp_json_encode( $merged ) : null;

			if ( false === $json ) {
				return false;
			}

			$now  = gmdate( 'Y-m-d H:i:s' );
			$old  = $stored['meta'];
			$set  = null === $json ? 'meta = NULL' : $wpdb->prepare( 'meta = %s', $json );
			$same = null === $old ? 'meta IS NULL' : $wpdb->prepare( 'BINARY meta = BINARY %s', $old );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; $set and $same are prepared above.
			$done = $wpdb->query( $wpdb->prepare( "UPDATE %i SET {$set}, updated_at = %s WHERE id = %d AND {$same}", $table, $now, $activation_id ) );

			if ( false === $done ) {
				return false;
			}

			// 0 rows: either someone wrote in between (merge again) or the row already held exactly this (done).
			if ( $done > 0 || $old === $json ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Live resources of a license: every live activation that is not a site, oldest first.
	 *
	 * @param int    $license_id License ID.
	 * @param string $kind       Only this kind; empty for all.
	 * @return array<int, array<string, mixed>> Rows with meta decoded.
	 */
	public static function resources( int $license_id, string $kind = '' ): array {
		$rows = array_filter(
			self::live_activations( $license_id ),
			static fn( $row ) => 'site' !== $row['kind'] && ( '' === $kind || $kind === $row['kind'] )
		);

		return array_values( array_map( array( __CLASS__, 'decode_meta' ), $rows ) );
	}

	/**
	 * Live resources of many licenses in one query: what resources() gives for each ID.
	 *
	 * @param int[]  $license_ids License IDs.
	 * @param string $kind        Only this kind; empty for all.
	 * @return array<int, array<int, array<string, mixed>>> Rows with meta decoded, oldest first, keyed by license ID; every asked ID is a key, with an empty list when it has none.
	 */
	public static function resources_for( array $license_ids, string $kind = '' ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $license_ids ), static fn( $id ) => $id > 0 ) ) );
		$out = array_fill_keys( $ids, array() );

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql   = "SELECT * FROM %i WHERE license_id IN ( $marks ) AND deactivated_at IS NULL AND kind <> 'site'";
			$args  = array_merge( array( Install::tables()['activations'] ), $chunk );

			if ( '' !== $kind ) {
				$sql   .= ' AND kind = %s';
				$args[] = $kind;
			}

			$sql .= ' ORDER BY activated_at ASC, id ASC';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table, always fresh; the placeholders are built to match the values.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

			foreach ( $rows as $row ) {
				$out[ (int) $row['license_id'] ][] = self::decode_meta( $row );
			}
		}

		return $out;
	}

	/**
	 * IDs of live resources: activations that are not closed and not a site.
	 *
	 * @param string $kind  Only this kind; empty for all kinds.
	 * @param int    $after Only IDs above this one; 0 for no lower bound.
	 * @param int    $limit Most IDs to return; 0 for no limit.
	 * @param string $order ASC or DESC, by ID.
	 * @return int[]
	 */
	public static function live_resource_ids( string $kind = '', int $after = 0, int $limit = 0, string $order = 'ASC' ): array {
		global $wpdb;

		$sql  = "SELECT id FROM %i WHERE deactivated_at IS NULL AND kind <> 'site'";
		$args = array( Install::tables()['activations'] );

		if ( '' !== $kind ) {
			$sql   .= ' AND kind = %s';
			$args[] = $kind;
		}

		if ( $after > 0 ) {
			$sql   .= ' AND id > %d';
			$args[] = $after;
		}

		$sql .= 'DESC' === strtoupper( $order ) ? ' ORDER BY id DESC' : ' ORDER BY id ASC';

		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d';
			$args[] = $limit;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; the SQL is built from fixed fragments and every value is a placeholder.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
	}

	/**
	 * IDs of live resources of a kind whose meta holds a key with exactly this value.
	 *
	 * The match is strict: 12 does not match "12" or 112. A SQL pattern narrows the rows,
	 * then the decoded meta decides.
	 *
	 * @param string $kind  Resource kind.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value to match with ===.
	 * @param string $order ASC or DESC, by ID.
	 * @return int[]
	 */
	public static function resource_ids_by_meta( string $kind, string $key, $value, string $order = 'ASC' ): array {
		return self::resource_ids_by_meta_any( $kind, $key, array( $value ), $order );
	}

	/**
	 * IDs of live resources of a kind whose meta holds a key with exactly one of these values, in one query.
	 *
	 * The match is strict and on the top level of the meta, as in resource_ids_by_meta(). The SQL pattern
	 * narrows on the key and, for whole numbers, text, booleans and null, on the encoded value too; the
	 * decoded meta decides. Each ID comes back once.
	 *
	 * @param string            $kind   Resource kind.
	 * @param string            $key    Meta key.
	 * @param array<int, mixed> $values Values, any of which matches with ===.
	 * @param string            $order  ASC or DESC, by ID.
	 * @return int[]
	 */
	public static function resource_ids_by_meta_any( string $kind, string $key, array $values, string $order = 'ASC' ): array {
		$values = array_values( $values );
		$ids    = array();

		if ( ! $values ) {
			return $ids;
		}

		foreach ( self::live_rows_with_key( $kind, $key, $order, $values ) as $row ) {
			$meta = self::decode_meta( $row )['meta'];

			if ( array_key_exists( $key, $meta ) && in_array( $meta[ $key ], $values, true ) ) {
				$ids[] = (int) $row['id'];
			}
		}

		return $ids;
	}

	/**
	 * IDs of live resources, of any kind, whose meta has this key set to something other than null.
	 *
	 * @param string $key Meta key.
	 * @return int[]
	 */
	public static function resource_ids_having_meta( string $key ): array {
		$ids = array();

		foreach ( self::live_rows_with_key( '', $key, 'ASC' ) as $row ) {
			$meta = self::decode_meta( $row )['meta'];

			if ( isset( $meta[ $key ] ) ) {
				$ids[] = (int) $row['id'];
			}
		}

		return $ids;
	}

	/**
	 * Resources whose license has a given source: live ones, and closed ones since a time.
	 *
	 * @param string      $source            License source, for example woocommerce.
	 * @param string|null $deactivated_since UTC datetime; closed rows from then on are included. Null for live rows only.
	 * @return array<int, array{id:int, activated_at:string, deactivated_at:?string}> Ordered by ID.
	 */
	public static function resources_of_source( string $source, ?string $deactivated_since = null ): array {
		global $wpdb;

		$sql  = "SELECT a.id, a.activated_at, a.deactivated_at FROM %i a INNER JOIN %i l ON l.id = a.license_id WHERE a.kind <> 'site' AND l.source = %s";
		$args = array( Install::tables()['activations'], Install::tables()['licenses'], $source );

		if ( null === $deactivated_since ) {
			$sql .= ' AND a.deactivated_at IS NULL';
		} else {
			$sql   .= ' AND ( a.deactivated_at IS NULL OR a.deactivated_at >= %s )';
			$args[] = $deactivated_since;
		}

		$sql .= ' ORDER BY a.id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom tables; the SQL is built from fixed fragments and every value is a placeholder.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		return array_map(
			static fn( $row ) => array(
				'id'             => (int) $row['id'],
				'activated_at'   => (string) $row['activated_at'],
				'deactivated_at' => null === $row['deactivated_at'] ? null : (string) $row['deactivated_at'],
			),
			$rows
		);
	}

	/**
	 * Live non-site rows whose meta text may hold a key, in ID order. Callers check the decoded meta.
	 *
	 * @param string            $kind   Only this kind; empty for all.
	 * @param string            $key    Meta key.
	 * @param string            $order  ASC or DESC.
	 * @param array<int, mixed> $values When every value is a whole number, text, a boolean or null: only rows whose meta text holds the key followed by one of them.
	 * @return array<int, array<string, mixed>>
	 */
	private static function live_rows_with_key( string $kind, string $key, string $order, array $values = array() ): array {
		global $wpdb;

		$prefix   = wp_json_encode( $key ) . ':';
		$patterns = array();

		// The stored meta is wp_json_encode() of the array, so an encoded scalar follows its key directly.
		foreach ( $values as $value ) {
			if ( ! is_int( $value ) && ! is_string( $value ) && ! is_bool( $value ) && null !== $value ) {
				$patterns = array();
				break;
			}

			$patterns[] = '%' . $wpdb->esc_like( $prefix . wp_json_encode( $value ) ) . '%';
		}

		if ( ! $patterns ) {
			$patterns = array( '%' . $wpdb->esc_like( $prefix ) . '%' );
		}

		$sql  = "SELECT id, meta FROM %i WHERE deactivated_at IS NULL AND kind <> 'site' AND ( " . implode( ' OR ', array_fill( 0, count( $patterns ), 'meta LIKE %s' ) ) . ' )';
		$args = array_merge( array( Install::tables()['activations'] ), $patterns );

		if ( '' !== $kind ) {
			$sql   .= ' AND kind = %s';
			$args[] = $kind;
		}

		$sql .= 'DESC' === strtoupper( $order ) ? ' ORDER BY id DESC' : ' ORDER BY id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; the SQL is built from fixed fragments and every value is a placeholder.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/**
	 * Several activation rows of any kind, live or closed, in one query.
	 *
	 * @param int[] $activation_ids Activation IDs.
	 * @return array<int, array<string, mixed>> Rows with meta decoded, keyed by ID; an unknown ID is left out.
	 */
	public static function activations( array $activation_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $activation_ids ), static fn( $id ) => $id > 0 ) ) );
		$out = array();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table, always fresh; the placeholders are built to match the IDs.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ( $marks )", array_merge( array( Install::tables()['activations'] ), $chunk ) ), ARRAY_A );

			foreach ( $rows as $row ) {
				$out[ (int) $row['id'] ] = self::decode_meta( $row );
			}
		}

		return $out;
	}

	/**
	 * One activation row of any kind, live or closed.
	 *
	 * @param int $activation_id Activation ID.
	 * @return array<string, mixed>|null Row with meta decoded.
	 */
	public static function activation( int $activation_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Install::tables()['activations'], $activation_id ), ARRAY_A );

		return $row ? self::decode_meta( $row ) : null;
	}

	/**
	 * The activation row for an action: read back, or, if it is gone already (another request
	 * removed it), the values written. Listeners always get an array.
	 *
	 * @param int                  $activation_id Activation ID.
	 * @param array<string, mixed> $fallback      The row as written.
	 * @return array<string, mixed> Row with meta decoded.
	 */
	private static function activation_or( int $activation_id, array $fallback ): array {
		$row = self::activation( $activation_id );

		if ( $row ) {
			return $row;
		}

		$fallback += array(
			'deactivated_at' => null,
			'meta'           => null,
			'updated_at'     => null,
		);

		return self::decode_meta( $fallback );
	}

	/**
	 * A live row as it is once closed.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $now Closing time.
	 * @return array<string, mixed>
	 */
	private static function closed( array $row, string $now ): array {
		$row['live_domain']    = null;
		$row['deactivated_at'] = $now;

		return $row;
	}

	/**
	 * The live activation of one kind and identifier, or null.
	 *
	 * @param int    $license_id License ID.
	 * @param string $kind       Kind.
	 * @param string $identifier Domain or resource identifier.
	 * @return array<string, mixed>|null
	 */
	private static function live_row( int $license_id, string $kind, string $identifier ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, always fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE license_id = %d AND kind = %s AND live_domain = %s', Install::tables()['activations'], $license_id, $kind, $identifier ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * May this kind and identifier be stored as a resource?
	 *
	 * @param string $kind       Kind.
	 * @param string $identifier Identifier.
	 */
	private static function valid_resource( string $kind, string $identifier ): bool {
		return 'site' !== $kind && 1 === preg_match( '/^[a-z0-9_-]{1,20}$/', $kind ) && 1 === preg_match( '/^[A-Za-z0-9._:-]{1,180}$/', $identifier );
	}

	/**
	 * The checks every new activation passes, in the order the Medusa contract fixes: status,
	 * expiry, already live, limit (counting every kind).
	 *
	 * @param array<string, mixed> $license         License.
	 * @param bool                 $already_live    Is this domain or resource already live?
	 * @param string               $already_message Message for the already-live outcome.
	 * @return array{success:bool, message:string, code:string}|null A result to return, or null to go ahead.
	 */
	private static function gate( array $license, bool $already_live, string $already_message ): ?array {
		if ( self::STATUS_ACTIVE !== $license['status'] ) {
			return array(
				'success' => false,
				'code'    => 'license_not_active',
				/* translators: %s: license status. Kept in English by default because API clients may compare it. */
				'message' => sprintf( 'License is %s', $license['status'] ),
			);
		}

		if ( self::is_past( $license['expires_at'] ) ) {
			return array(
				'success' => false,
				'code'    => 'license_expired',
				'message' => 'License has expired',
			);
		}

		if ( $already_live ) {
			return array(
				'success' => true,
				'code'    => 'already_active',
				'message' => $already_message,
			);
		}

		if ( $license['max_activations'] > 0 && count( self::live_activations( (int) $license['id'] ) ) >= $license['max_activations'] ) {
			return array(
				'success' => false,
				'code'    => 'activation_limit',
				'message' => sprintf( 'Maximum activations reached (%d)', $license['max_activations'] ),
			);
		}

		return null;
	}

	/**
	 * Decodes an activation row's meta JSON to an array (empty when none).
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode_meta( array $row ): array {
		$decoded     = isset( $row['meta'] ) ? json_decode( (string) $row['meta'], true ) : null;
		$row['meta'] = is_array( $decoded ) ? $decoded : array();

		return $row;
	}

	/**
	 * ISO 8601 in UTC with milliseconds, as JavaScript's Date#toJSON writes it, or null.
	 *
	 * @param string|null $db_date MySQL datetime in UTC.
	 */
	public static function iso( ?string $db_date ): ?string {
		return null === $db_date ? null : gmdate( 'Y-m-d\TH:i:s.000\Z', (int) strtotime( $db_date . ' UTC' ) );
	}

	/**
	 * Typed values from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		// An internal marker, not part of a license's public shape.
		unset( $row['issue_key'] );

		foreach ( array( 'id', 'max_activations' ) as $int ) {
			$row[ $int ] = (int) $row[ $int ];
		}

		foreach ( array( 'user_id', 'product_id', 'variation_id', 'order_id', 'subscription_id' ) as $nullable ) {
			$row[ $nullable ] = null === $row[ $nullable ] ? null : (int) $row[ $nullable ];
		}

		return $row;
	}

	/**
	 * A date for the database: accepts null, a timestamp, or any string strtotime() reads.
	 *
	 * @param mixed $value Date.
	 */
	private static function to_db_date( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$time = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );

		return false === $time ? null : gmdate( 'Y-m-d H:i:s', $time );
	}
}
