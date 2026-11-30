<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Support requests: `POST /plugin/v1/wordpress/support-request` (the contract is
 * `contract/plugin-support-request/README.md`).
 *
 * One multipart request carries the administrator's description, the reply address, the
 * site address and the site information PDF. The panel queues one email to Durabl
 * support, the recipient fixed on its side, with the reply address as `Reply-To`.
 *
 * The installation token goes with it when there is one, and the panel then names the
 * installation and the account. A token the panel refuses (401) is answered with a refusal
 * rather than served as anonymous, so the request is repeated once without it: a site
 * whose connection broke still reaches support (the client has already raised the
 * reconnect flag by then). Without a token the request goes once, unauthenticated.
 *
 * The part names and the file name are constants: the multipart builder writes them into
 * the part headers as they are, so nothing a user typed may ever reach them.
 */
class SupportConnection extends AbstractConnection {

	private const PATH = '/wordpress/support-request';

	/** The status the panel answers a token it no longer accepts with. */
	private const STATUS_UNAUTHORIZED = 401;

	/**
	 * Send one support request.
	 *
	 * @throws ApiException When the panel did not queue it: any status but 200 with
	 *                      `status: queued`, or no answer at all.
	 */
	public function submit( string $message, string $reply_to, string $site_url, string $pdf ): void {
		$fields = array(
			'message'  => $message,
			'reply_to' => $reply_to,
			'site_url' => $site_url,
		);
		$files  = array(
			array(
				'name'         => 'report',
				'filename'     => 'site-information-report.pdf',
				'contents'     => $pdf,
				'content_type' => 'application/pdf',
			),
		);

		$response = null;
		if ( $this->client->has_credentials() ) {
			try {
				$response = $this->client->post_multipart( self::PATH, $fields, $files );
			} catch ( ApiException $e ) {
				if ( self::STATUS_UNAUTHORIZED !== $e->status ) {
					throw $e;
				}
			}
		}
		if ( null === $response ) {
			$response = $this->client->post_multipart( self::PATH, $fields, $files, false );
		}

		$resource = $this->resource( $response );
		if ( 'queued' !== ( $resource['status'] ?? null ) ) {
			throw new ApiException( 'The support request was not queued.' );
		}
	}
}
