<?php
/**
 * Stored value counter for the schema diff (WP 4.5b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\SchemaIO;

use NFields\Backend\BackendInterface;
use NFields\Storage\FieldMap;

defined( 'ABSPATH' ) || exit;

/**
 * How many values NF holds for a field key. Read only, through the backend.
 */
final class StoredValueCounter {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db  Backend.
	 * @param FieldMap         $map Field map.
	 */
	public function __construct( private BackendInterface $db, private FieldMap $map ) {}

	/**
	 * Count the values of a field.
	 *
	 * @param string $key Field key.
	 * @return int|null Null when the field is unknown to NF or holds no values of its own (a group or link).
	 */
	public function __invoke( string $key ): ?int {
		$def = $this->map->byKey( $key );
		if ( null === $def || ! $def->table->hasValues() ) {
			return null;
		}
		$row = $this->db->select( 'SELECT COUNT(*) AS n FROM ' . $this->db->table( $def->table->table() ) . ' WHERE field_id = ?', array( $def->id ) );
		return (int) ( $row[0]['n'] ?? 0 );
	}
}
