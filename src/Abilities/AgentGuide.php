<?php
/**
 * Builds the Markdown guide that people give to their AI agents.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Abilities;

/**
 * The guide is generated from the abilities that are registered in the `nfields` category, so it cannot drift from the code.
 * `render()` is pure: it takes plain ability descriptors and optional site facts. `registered()` reads the Abilities API.
 * The guide never holds secrets, option values, field values, user names or keys.
 */
final class AgentGuide {

	/**
	 * Descriptors of the registered `nfields/*` abilities, sorted by name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function registered(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$out = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = (string) $ability->get_name();
			if ( ! str_starts_with( $name, Registrar::CATEGORY . '/' ) || Registrar::CATEGORY !== $ability->get_category() ) {
				continue;
			}
			$meta         = $ability->get_meta();
			$annotations  = is_array( $meta['annotations'] ?? null ) ? $meta['annotations'] : array();
			$out[ $name ] = array(
				'name'          => $name,
				'label'         => (string) $ability->get_label(),
				'description'   => (string) $ability->get_description(),
				'readonly'      => ! empty( $annotations['readonly'] ),
				'destructive'   => ! empty( $annotations['destructive'] ),
				'idempotent'    => ! empty( $annotations['idempotent'] ),
				'capability'    => (string) ( $meta['nfields_capability'] ?? '' ),
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
			);
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Render the guide.
	 *
	 * @param array<int,array<string,mixed>> $abilities Ability descriptors.
	 * @param array<string,mixed>|null       $site      Site facts (`url`, `ai_writes`, `post_types`, `collections`), or null for the generic guide.
	 * @return string
	 */
	public static function render( array $abilities, ?array $site = null ): string {
		$md  = "# Normalized Fields: guide for AI agents\n\n";
		$md .= 'Normalized Fields (NF) is a WordPress plugin that stores custom field data in typed database tables and keeps the ACF PHP API. ';
		$md .= "You reach it through WordPress's Abilities API. Each ability below has a name, a JSON input schema and a JSON output schema.\n\n";
		$md .= "## Rules\n\n";
		$md .= "- Call `nfields/describe-schema` before anything else, and never guess collection names, field names or field keys.\n";
		$md .= "- Abilities that save data are marked **write**. They work only when an administrator has turned on AI writes in the NF settings; otherwise they return an error.\n";
		$md .= "- Every call is checked against the capabilities of the user you authenticate as. A refused call returns an error; do not retry it with other credentials.\n";
		$md .= "- Queries are JSON filters on exposed fields, never SQL.\n\n";
		$md .= "## How to call an ability\n\n";
		$md .= "Use core's Abilities REST routes under `/wp-json/wp-abilities/v1/`. Authenticate with an application password of a user who has the needed capability (HTTP Basic auth).\n\n";
		$md .= "- List the abilities: `GET /wp-json/wp-abilities/v1/abilities?category=nfields`\n";
		$md .= "- Run a read ability: `GET /wp-json/wp-abilities/v1/abilities/<name>/run?input[<key>]=<value>`\n";
		$md .= "- Run any other ability: `POST` on the same route with a JSON body `{\"input\": { ... }}`; abilities that delete use `DELETE` with the same body. Each ability below names its method.\n\n";

		if ( null !== $site ) {
			$md .= self::renderSite( $site );
		}

		$md .= "## Abilities\n\n";
		if ( array() === $abilities ) {
			$md .= "No abilities are registered.\n";
		}
		foreach ( $abilities as $ability ) {
			$md .= self::renderAbility( $ability );
		}
		return rtrim( $md ) . "\n";
	}

	/**
	 * The site-specific section.
	 *
	 * @param array<string,mixed> $site Site facts.
	 * @return string
	 */
	private static function renderSite( array $site ): string {
		$md    = "## This site\n\n";
		$md   .= '- Site URL: ' . self::line( (string) ( $site['url'] ?? '' ) ) . "\n";
		$md   .= '- AI writes: ' . ( ! empty( $site['ai_writes'] ) ? 'on (write abilities can save data)' : 'off (write abilities are refused)' ) . "\n";
		$types = array_map( 'strval', is_array( $site['post_types'] ?? null ) ? $site['post_types'] : array() );
		$md   .= '- Post types AI may touch: ' . ( array() === $types ? 'none' : '`' . implode( '`, `', array_map( array( self::class, 'line' ), $types ) ) . '`' ) . "\n";
		if ( isset( $site['collections'] ) && is_array( $site['collections'] ) ) {
			$md .= "\n### Collections and field names\n\n";
			if ( array() === $site['collections'] ) {
				$md .= "No collections are exposed.\n";
			}
			foreach ( $site['collections'] as $collection ) {
				if ( ! is_array( $collection ) ) {
					continue;
				}
				$md .= '- **' . self::line( (string) ( $collection['title'] ?? '' ) ) . '** (`' . self::line( (string) ( $collection['key'] ?? '' ) ) . "`)\n";
				foreach ( is_array( $collection['fields'] ?? null ) ? $collection['fields'] : array() as $field ) {
					if ( is_array( $field ) && isset( $field['name'] ) ) {
						$md .= '  - `' . self::line( (string) $field['name'] ) . '` (' . self::line( (string) ( $field['type'] ?? '' ) ) . ")\n";
					}
				}
			}
		}
		return $md . "\n";
	}

	/**
	 * One ability section.
	 *
	 * @param array<string,mixed> $a Descriptor.
	 * @return string
	 */
	private static function renderAbility( array $a ): string {
		$name  = (string) $a['name'];
		$kind  = ! empty( $a['readonly'] ) ? 'read' : ( ! empty( $a['destructive'] ) ? 'write, destructive' : 'write' );
		$input = is_array( $a['input_schema'] ?? null ) ? $a['input_schema'] : array();
		$md    = '### `' . $name . "`\n\n";
		$md   .= '**' . self::line( (string) ( $a['label'] ?? '' ) ) . '** (' . $kind . ")\n\n";
		$md   .= self::line( (string) ( $a['description'] ?? '' ) ) . "\n\n";
		$md   .= 'Method: `' . self::method( $a ) . "`\n\n";
		$md   .= 'Needs: ' . ( '' !== (string) ( $a['capability'] ?? '' ) ? self::line( (string) $a['capability'] ) : 'a signed-in user' ) . "\n\n";
		$md   .= "Input schema:\n\n" . self::json( $input ) . "\n\n";
		$md   .= "Output schema:\n\n" . self::json( is_array( $a['output_schema'] ?? null ) ? $a['output_schema'] : array() ) . "\n\n";
		$md   .= "Example input:\n\n" . self::json( self::example( $input ) ) . "\n\n";
		return $md;
	}

	/**
	 * HTTP method of the run route, by the rule core uses: read-only is GET, destructive and idempotent is DELETE, else POST.
	 *
	 * @param array<string,mixed> $a Descriptor.
	 * @return string
	 */
	private static function method( array $a ): string {
		if ( ! empty( $a['readonly'] ) ) {
			return 'GET';
		}
		return ! empty( $a['destructive'] ) && ! empty( $a['idempotent'] ) ? 'DELETE' : 'POST';
	}

	/**
	 * An example input built from the required properties of a schema.
	 *
	 * @param array<string,mixed> $schema Input schema.
	 * @return array<string,mixed>
	 */
	public static function example( array $schema ): array {
		$props    = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
		$required = is_array( $schema['required'] ?? null ) ? $schema['required'] : array();
		$out      = array();
		foreach ( $required as $key ) {
			$prop                 = is_array( $props[ $key ] ?? null ) ? $props[ $key ] : array();
			$out[ (string) $key ] = self::sample( $prop );
		}
		return $out;
	}

	/**
	 * A sample value for one property.
	 *
	 * @param array<string,mixed> $prop Property schema.
	 * @return mixed
	 */
	private static function sample( array $prop ): mixed {
		if ( is_array( $prop['enum'] ?? null ) && array() !== $prop['enum'] ) {
			return reset( $prop['enum'] );
		}
		$type = $prop['type'] ?? 'string';
		$type = is_array( $type ) ? ( in_array( 'integer', $type, true ) ? 'integer' : (string) reset( $type ) ) : (string) $type;
		return match ( $type ) {
			'integer', 'number' => 1,
			'boolean' => true,
			'array'   => array(),
			'object'  => new \stdClass(),
			default   => 'example',
		};
	}

	/**
	 * A fenced JSON block.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	private static function json( mixed $data ): string {
		$json = wp_json_encode( array() === $data ? new \stdClass() : $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return "```json\n" . ( false === $json ? '{}' : $json ) . "\n```";
	}

	/**
	 * Collapse text to one line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function line( string $text ): string {
		return trim( str_replace( array( '`', '*' ), array( "'", '' ), (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ) );
	}
}
