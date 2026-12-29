<?php
/**
 * Render scenario: starter-theme style Twig templates rendered through Timber, compared between ACF and NF.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

final class TimberRenderScenario implements ScenarioInterface {

	/**
	 * @param int[]    $post_ids   Bench posts to render.
	 * @param string[] $theme_dirs Timber theme directories whose views are rendered too.
	 */
	public function __construct( private readonly array $post_ids, private readonly array $theme_dirs = array() ) {}

	public function name(): string {
		return 'timber-render';
	}

	/**
	 * Templates as a Timber starter theme writes them: `post.meta()` for fields, loops for Series rows and relationships.
	 *
	 * @return array<string,string>
	 */
	public static function templates(): array {
		return array(
			'scalars'    => '{{ post.title }}|{{ post.meta("venue") }}|{{ post.meta("price") }}|{{ post.meta("capacity") }}|{{ post.meta("event_date") }}|{% if post.meta("featured") %}featured{% else %}regular{% endif %}',
			'checkbox'   => '{% for c in post.meta("categories") %}<li>{{ c }}</li>{% endfor %}',
			'series'     => '{% for s in post.meta("sessions") %}<tr><td>{{ loop.index }}</td><td>{{ s.date }}</td><td>{{ s.time }}</td><td>{{ s.room }}</td></tr>{% endfor %}',
			'text-block' => '{% for n in 1..10 %}{{ post.meta("text_" ~ n) }};{% endfor %}',
			'missing'    => '[{{ post.meta("no_such_field") }}]',
			'raw-meta'   => '{{ post.raw_meta("venue") }}|{{ post.raw_meta("price") }}',
		);
	}

	public function steps(): array {
		$fn    = __NAMESPACE__ . '\\render_timber_template';
		$steps = array();
		foreach ( $this->post_ids as $post_id ) {
			foreach ( self::templates() as $label => $twig ) {
				$steps[] = new Step( $fn, array( $twig, $post_id ), "render:{$label}:{$post_id}" );
			}
			// Timber's transform_value: relationship targets become Timber posts, dates DateTime objects.
			$steps[] = new Step( $fn, array( '{% for a in post.meta("artists") %}{{ a.title }};{% endfor %}', $post_id, true ), "render:artists-transformed:{$post_id}" );
			$steps[] = new Step( $fn, array( '{{ post.meta("event_date")|date("Y-m-d") }}', $post_id, true ), "render:date-transformed:{$post_id}" );
		}
		$views = array( 'single.twig', 'page.twig', 'index.twig' );
		foreach ( $this->theme_dirs as $dir ) {
			foreach ( $views as $view ) {
				if ( ! is_file( $dir . '/views/templates/' . $view ) && ! is_file( $dir . '/views/' . $view ) && ! is_file( $dir . '/templates/' . $view ) ) {
					continue;
				}
				foreach ( $this->post_ids as $post_id ) {
					$steps[] = new Step( __NAMESPACE__ . '\\render_theme_view', array( $dir, $view, $post_id ), 'theme:' . basename( $dir ) . ":{$view}:{$post_id}" );
				}
			}
		}
		return $steps;
	}
}
