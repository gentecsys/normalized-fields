<?php
/**
 * Field values in WordPress's personal data tools (Tools > Export / Erase Personal Data).
 *
 * @package NF
 */

namespace NF\Admin;

use NF\Rest\AdminObjectFormController;

/**
 * Exports the values of user and comment fields for a person's email address. Values are only erased for the fields a
 * site names with the `nf/privacy/erase_field` filter; the rest are reported as kept.
 */
final class PersonalData {

	/**
	 * Comments looked at per page of a request.
	 */
	private const PER_PAGE = 100;

	/**
	 * Name of the exporter and eraser.
	 */
	private const ID = 'normalized-fields';

	/**
	 * Constructor.
	 *
	 * @param AdminObjectFormController $form Finds the fields of an object.
	 * @param HistoryText               $text Turns a raw value into text.
	 */
	public function __construct( private readonly AdminObjectFormController $form, private readonly HistoryText $text ) {}

	/**
	 * Add the exporter and the eraser. The eraser goes before core's, which removes the email address from comments.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'addExporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'addEraser' ), 5 );
	}

	/**
	 * Filter `wp_privacy_personal_data_exporters`.
	 *
	 * @param mixed $exporters Exporters.
	 * @return mixed
	 */
	public function addExporter( mixed $exporters ): mixed {
		if ( is_array( $exporters ) ) {
			$exporters[ self::ID ] = array(
				'exporter_friendly_name' => __( 'Normalized Fields', 'normalized-fields' ),
				'callback'               => array( $this, 'export' ),
			);
		}
		return $exporters;
	}

	/**
	 * Filter `wp_privacy_personal_data_erasers`.
	 *
	 * @param mixed $erasers Erasers.
	 * @return mixed
	 */
	public function addEraser( mixed $erasers ): mixed {
		if ( is_array( $erasers ) ) {
			$erasers[ self::ID ] = array(
				'eraser_friendly_name' => __( 'Normalized Fields', 'normalized-fields' ),
				'callback'             => array( $this, 'erase' ),
			);
		}
		return $erasers;
	}

	/**
	 * Export one page of a person's field values.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( $email, $page = 1 ): array {
		$objects = $this->objects( (string) $email, max( 1, (int) $page ) );
		$out     = array();
		foreach ( $objects['items'] as $item ) {
			$data = array();
			foreach ( $this->values( $item['type'], $item['id'] ) as $row ) {
				$value = $this->text->full( $row['field'], $row['value'] );
				if ( '' !== $value ) {
					$data[] = array(
						'name'  => self::label( $row['field'] ),
						'value' => esc_html( $value ),
					);
				}
			}
			if ( array() !== $data ) {
				$out[] = array(
					'group_id'    => 'nf-' . $item['type'] . '-fields',
					'group_label' => 'user' === $item['type'] ? __( 'User fields', 'normalized-fields' ) : __( 'Comment fields', 'normalized-fields' ),
					'item_id'     => 'nf-' . $item['type'] . '-' . $item['id'],
					'data'        => $data,
				);
			}
		}
		return array(
			'data' => $out,
			'done' => $objects['done'],
		);
	}

	/**
	 * Erase one page of a person's field values: only the fields the site chose.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( $email, $page = 1 ): array {
		$objects = $this->objects( (string) $email, max( 1, (int) $page ) );
		$removed = false;
		$kept    = array();
		foreach ( $objects['items'] as $item ) {
			foreach ( $this->values( $item['type'], $item['id'] ) as $row ) {
				if ( '' === $this->text->full( $row['field'], $row['value'] ) ) {
					continue;
				}
				/**
				 * Filters whether the personal data eraser deletes a field's value. Default false: the value is kept and reported.
				 *
				 * @param bool                $erase Whether to delete the value.
				 * @param array<string,mixed> $field Field definition.
				 * @param string              $type  `user` or `comment`.
				 * @param int                 $id    User or comment ID.
				 */
				if ( true === apply_filters( 'nf/privacy/erase_field', false, $row['field'], $item['type'], $item['id'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
					delete_field( (string) $row['field']['key'], $row['acf_id'] );
					$removed = true;
				} else {
					$kept[ self::label( $row['field'] ) ] = true;
				}
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => array() !== $kept,
			'messages'       => array() === $kept ? array() : array(
				sprintf(
					/* translators: %s: field labels, comma separated. */
					__( 'These custom fields were kept and can be cleared on the edit screen: %s.', 'normalized-fields' ),
					implode( ', ', array_keys( $kept ) )
				),
			),
			'done'           => $objects['done'],
		);
	}

	/**
	 * The user (first page only) and one page of the comments with an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{items:array<int,array{type:string,id:int}>,done:bool}
	 */
	private function objects( string $email, int $page ): array {
		$items = array();
		$user  = 1 === $page ? get_user_by( 'email', $email ) : false;
		if ( $user instanceof \WP_User ) {
			$items[] = array(
				'type' => 'user',
				'id'   => $user->ID,
			);
		}
		$ids = '' === $email ? array() : (array) get_comments(
			array(
				'author_email'              => $email,
				'number'                    => self::PER_PAGE,
				'paged'                     => $page,
				'orderby'                   => 'comment_ID',
				'order'                     => 'ASC',
				'fields'                    => 'ids',
				'update_comment_meta_cache' => false,
			)
		);
		foreach ( $ids as $id ) {
			$items[] = array(
				'type' => 'comment',
				'id'   => (int) $id,
			);
		}
		return array(
			'items' => $items,
			'done'  => count( $ids ) < self::PER_PAGE,
		);
	}

	/**
	 * Raw values of an object's fields. Passwords are left out.
	 *
	 * @param string $type `user` or `comment`.
	 * @param int    $id   Object ID.
	 * @return array<int,array{field:array<string,mixed>,value:mixed,acf_id:string}>
	 */
	private function values( string $type, int $id ): array {
		$target = $this->form->target( $type, (string) $id );
		if ( null === $target ) {
			return array();
		}
		$fields = $this->form->fieldsOf( $target );
		if ( 'user' === $type ) {
			// Fields shown only on the registration form hold values of the user too.
			$target['screen']['user_form'] = 'register';
			$fields                       += $this->form->fieldsOf( $target );
		}
		$out = array();
		foreach ( $fields as $key => $field ) {
			if ( 'password' !== ( $field['type'] ?? '' ) ) {
				$out[] = array(
					'field'  => $field,
					'value'  => get_field( (string) $key, $target['acf_id'], false ),
					'acf_id' => (string) $target['acf_id'],
				);
			}
		}
		return $out;
	}

	/**
	 * A field's label, or its name.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return string
	 */
	private static function label( array $field ): string {
		$label = wp_strip_all_tags( (string) ( $field['label'] ?? '' ) );
		return '' !== $label ? $label : (string) ( $field['name'] ?? '' );
	}
}
