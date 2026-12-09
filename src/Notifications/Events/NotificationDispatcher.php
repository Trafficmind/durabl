<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Compat\Locales;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Delivery;
use Durabl\Plugin\Notifications\DeliveryResolver;
use Durabl\Plugin\Notifications\DeliveryStatus;
use Durabl\Plugin\Notifications\EmailTemplateRenderer;
use Durabl\Plugin\Notifications\InstallationLocale;
use Durabl\Plugin\Notifications\MailerResult;
use Durabl\Plugin\Notifications\Report\ReportGraphics;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * The one entry a feature calls to send a notification event.
 *
 * `dispatch()` applies, in order: whether the event exists in the installation's state
 * ({@see EventAvailability}: S1/S2/S3, consent, subscription), the group and event switches ({@see EventSettings}), the
 * alert limit of the event's type ({@see AlertLimiter}, which may hand it to {@see AlertDigest}), the template ({@see EmailTemplateRenderer}) and the
 * delivery layer ({@see DeliveryResolver}: the owner through the panel, the rest through
 * `wp_mail()`), then records each channel's outcome ({@see DeliveryStatus}). It never throws: a
 * render or transport failure is logged or becomes a recorded error, because the callers run inside a sign-in, a scan close or a cron tick that
 * must not die for an email.
 *
 * What a producer keeps for itself: whether the event *happened* (the attack threshold's
 * counter, the sign-in role filter, a scan's severity threshold — the event's parameters are
 * {@see EventSettings::params()}) and the `data` fields {@see EventCatalogue::data_contract()}
 * lists. The dispatcher fills `site_name`, `site_url` and the contract's `report_url` when the producer leaves them out,
 * then cuts the free-text fields to the contract's byte limits ({@see EventDataCut}). The city of an
 * event's addresses ({@see EventLocations}) is looked up only once the alert limit lets the event
 * through, so a held-back or summarised alert costs no lookup.
 *
 * The images of a scheduled report or sign-in alert ({@see ReportGraphics}) are built here,
 * beside the event, and handed to the renderer apart from its data: no event data ever carries
 * an image.
 *
 * **On a network the whole send runs on the main site.** Recipients and delivery settings are a
 * blog's options while an event is the installation's, and whichever blog's request raised it
 * must not change who is told — the pattern `ScanNotificationDispatcher` has always used.
 */
class NotificationDispatcher {

	/** @var DeliveryResolver */
	private $delivery;

	/** @var EmailTemplateRenderer */
	private $templates;

	/** @var AlertLimiter */
	private $limiter;

	/** @var EventAvailability */
	private $availability;

	/** @var ReportGraphics */
	private $graphics;

	/** @var EventLocations|null */
	private $locations;

	public function __construct(
		DeliveryResolver $delivery,
		EmailTemplateRenderer $templates,
		AlertLimiter $limiter,
		EventAvailability $availability,
		ReportGraphics $graphics,
		?EventLocations $locations = null
	) {
		$this->delivery     = $delivery;
		$this->templates    = $templates;
		$this->limiter      = $limiter;
		$this->availability = $availability;
		$this->graphics     = $graphics;
		$this->locations    = $locations;
	}

	/**
	 * Send one event.
	 *
	 * A batched event over its hourly limit goes into {@see AlertDigest} and answers null; a service
	 * event (the digest itself) skips the switches and the limit.
	 *
	 * @param NotificationEvent                                    $event    The event and its data.
	 * @param array{subject:string,body:string,is_html:bool}|null $rendered The finished email when the caller built it itself (the scan report); otherwise rendered from the event's template.
	 * @return MailerResult|null The outcome over every channel ({@see \Durabl\Plugin\Notifications\Delivery::summary()}: sent when
	 *                           any channel delivered), skipped when nobody is configured to receive it (checked before the
	 *                           limit and the rendering, and not a failure to retry), or null when nothing was attempted — the
	 *                           event is off, the alert limit held it back or it could not be rendered.
	 */
	public function dispatch( NotificationEvent $event, ?array $rendered = null ): ?MailerResult {
		$id      = $event->id();
		$service = EventCatalogue::is_service_event( $id );
		if ( ! $service && ( ! EventCatalogue::exists( $id ) || ! EventSettings::is_enabled( $id ) || ! $this->availability->sendable( $id ) ) ) {
			return null;
		}
		$event = EventSubsite::attach( $event );

		return ScanSites::within(
			ScanSites::main_site_id(),
			function () use ( $event, $rendered, $id, $service ): ?MailerResult {
				// Nobody to tell: no alert-limit slot, no rendering, and an answer a producer takes as handled.
				if ( ! $this->delivery->reaches_anyone() ) {
					return MailerResult::skipped( Delivery::CHANNEL_WORDPRESS, __( 'No recipients configured.', 'durabl' ) );
				}

				$defaults = array(
					'site_name' => ScanSites::network_identity()['name'],
					'site_url'  => OriginAuth::saved_host_url( (string) network_home_url() ),
				);
				if ( array_key_exists( 'report_url', EventCatalogue::data_contract( $id ) ) ) {
					$defaults['report_url'] = ReportLinks::event( $id );
				}
				$event = $event->with_defaults( $defaults );
				// Last, so the filled site and subsite names are cut too: both copies of the email get the same data.
				$event = $event->with_data( EventDataCut::apply( $event->is_test() ? EventDataCut::TEST_LIMITS : EventCatalogue::cut_limits( $id ), $event->data() ) );

				if ( ! $service ) {
					$decision = $this->limiter->admit( $id );
					if ( AlertLimiter::BATCH === $decision ) {
						AlertDigest::add( $event );
						return null;
					}
					if ( AlertLimiter::SEND !== $decision ) {
						return null;
					}
				}

				if ( null !== $this->locations && array() !== $event->addresses() ) {
					try {
						$event = $this->locations->fill( $event );
						$event = $event->with_data( EventDataCut::apply( $event->is_test() ? EventDataCut::TEST_LIMITS : EventCatalogue::cut_limits( $id ), $event->data() ) );
					} catch ( \Throwable $throwable ) {
						Logger::log_warning(
							'[messages] The city of a notification\'s addresses could not be added; the email shows the country only.',
							array(
								'event'     => $id,
								'exception' => get_class( $throwable ),
							)
						);
					}
				}

				$recipient_rendered = null;
				if ( null === $rendered ) {
					// The installation's language (D16) — the main site's on a network — not that of the administrator whose request raised it.
					$switched = false;
					try {
						$switched = Locales::switch_to( InstallationLocale::locale() );
						$graphics = $this->graphics->for_event( $id, $event->data() );
						$rendered = $this->templates->render_event( $id, $event->data(), $event->is_test(), $graphics );
						if ( ! InstallationTokenState::ownership_unproven() ) {
							$recipient_rendered = $this->templates->render_event( $id, $event->data(), $event->is_test(), $graphics, true );
						}
					} catch ( \Throwable $throwable ) {
						Logger::log_warning(
							'[messages] A notification email could not be rendered.',
							array(
								'event'     => $id,
								'exception' => get_class( $throwable ),
							)
						);
						if ( ! $service ) {
							$this->limiter->release( $id );
						}

						return null;
					} finally {
						if ( $switched ) {
							restore_previous_locale();
						}
					}
				}

				// Each transport's throw is its channel's error inside the resolver.
				$delivery = $this->delivery->deliver( $event, $rendered, $recipient_rendered );
				DeliveryStatus::record( $delivery, $id );

				return $delivery->summary();
			}
		);
	}
}
