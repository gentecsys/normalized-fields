<?php
/**
 * Checks a media-library PDF before it is sent to a model.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Resolves an attachment ID to a readable PDF within the size and page limits.
 */
final class PdfSource {

	/**
	 * Largest PDF sent to a model, in bytes.
	 */
	public const MAX_BYTES = 10485760;

	/**
	 * Most pages a PDF may have.
	 */
	public const MAX_PAGES = 50;

	/**
	 * Resolve an attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array{path:string,mime:string}|\WP_Error
	 */
	public function resolve( int $attachment_id ): array|\WP_Error {
		$post = $attachment_id > 0 ? get_post( $attachment_id ) : null;
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! current_user_can( 'read_post', $post->ID ) ) {
			return new \WP_Error( 'nfields_ai_pdf_invalid', __( 'Pick a PDF from the media library.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$path = get_attached_file( $post->ID );
		if ( 'application/pdf' !== $post->post_mime_type || ! is_string( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new \WP_Error( 'nfields_ai_pdf_invalid', __( 'Pick a PDF from the media library.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$size = filesize( $path );
		if ( false === $size || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'nfields_ai_pdf_too_large', __( 'The PDF is too large to read (10 MB at most).', 'normalized-fields' ), array( 'status' => 413 ) );
		}
		$pages = $this->pages( $path );
		if ( $pages > self::MAX_PAGES ) {
			return new \WP_Error( 'nfields_ai_pdf_too_many_pages', __( 'The PDF has too many pages to read (50 at most).', 'normalized-fields' ), array( 'status' => 413 ) );
		}
		return array(
			'path' => $path,
			'mime' => 'application/pdf',
		);
	}

	/**
	 * Count pages by their page objects. PDFs that hide them in compressed object streams count as zero.
	 *
	 * @param string $path File path.
	 * @return int
	 */
	private function pages( string $path ): int {
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload file.
		return false === $data ? 0 : (int) preg_match_all( '#/Type\s*/Page(?![a-zA-Z])#', $data );
	}
}
