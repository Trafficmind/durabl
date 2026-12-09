<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Passkey;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Graphics\EmailGraphics;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Service\IpLocationService;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * "A passkey was added to your account" — the one email this feature sends.
 *
 * A new credential on an account is the event worth mailing about: it is the only
 * change here that an attacker who already holds a session would make, and the account
 * holder is the only person who can tell that it was not them.
 *
 * **It goes through the `wp_mail()` transport but not through `DeliveryResolver`,** and
 * both halves of that are deliberate. The transport is reused because it sends as the
 * site (WordPress's own sender, or the SMTP plugin's), which is what keeps this mail out
 * of a spam folder. The resolver is not, because its recipients are the *installation's*:
 * it mails the Trafficmind account owner and the installation's recipient list, while this
 * message is for the one account holder who registered the passkey.
 *
 * The email names the registration's place and the client address only when that address is
 * vouched for. With the city lookup available ({@see IpLocationService}) the email is built and
 * sent after the response ({@see DeferredDispatch::after_response()}), never while the account
 * holder waits: the place gains its city and the map is zoomed to the country with a pin on it.
 * Otherwise the map is the world map with the country highlighted. No sparkline is drawn.
 *
 * Failure is logged and swallowed. The credential is registered either way, and a mail
 * server that is down must not turn a successful registration into an error.
 */
class PasskeyRegisteredNotice {

	/** Fired by {@see \Durabl\Plugin\Service\PasskeyService::finish_registration()}. */
	public const HOOK = DURABL_PREFIX . 'passkey_registered';

	/** @var AccountMail */
	private $mail;
	/** @var TwoFactorService */
	private $two_factor;
	/** @var PasskeyRepository */
	private $passkeys;
	/** @var callable(): EmailGraphics */
	private $graphics;
	/** @var IpLocationService|null */
	private $locations;

	/**
	 * The graphics engine comes through a provider, so registering the hook builds none.
	 *
	 * @param callable(): EmailGraphics $graphics  Answers the graphics engine. Called only when a map is drawn.
	 * @param IpLocationService|null    $locations The city lookup; without it the email is sent at once, with the country only.
	 */
	public function __construct(
		AccountMail $mail,
		TwoFactorService $two_factor,
		PasskeyRepository $passkeys,
		callable $graphics,
		?IpLocationService $locations = null
	) {
		$this->mail       = $mail;
		$this->two_factor = $two_factor;
		$this->passkeys   = $passkeys;
		$this->graphics   = $graphics;
		$this->locations  = $locations;
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'notify' ), 10, 2 );
	}

	public function notify( \WP_User $user, Passkey $passkey ): void {
		$recipients = $this->recipients( $user );

		if ( array() === $recipients ) {
			return;
		}

		$request  = Request::instance();
		$country  = self::country();
		$ip       = $request->is_ip_vouched() ? $request->get_ip() : '';
		$families = LoginEventFacts::device_families();
		$count    = $this->passkeys->count_for_user( $user->ID );

		if ( null === $this->locations ) {
			$this->send( $user, $passkey, $recipients, $country, $ip, $families, $count, null );
			return;
		}

		DeferredDispatch::after_response(
			function () use ( $user, $passkey, $recipients, $country, $ip, $families, $count ): void {
				$this->send( $user, $passkey, $recipients, $country, $ip, $families, $count, $this->place( $country, $ip ) );
			}
		);
	}

	/**
	 * Send the email to each recipient.
	 *
	 * @param string[]                                                                                    $recipients
	 * @param array{browser?: string, os?: string}                                                         $families
	 * @param array{city: string, region: string, latitude_e4: ?int, longitude_e4: ?int}|null              $place The city of the address, when the lookup found one in the same country.
	 */
	private function send( \WP_User $user, Passkey $passkey, array $recipients, string $country, string $ip, array $families, int $count, ?array $place ): void {
		foreach ( $recipients as $address ) {
			$sent = $this->mail->send_template(
				$user,
				$address,
				'passkey-added',
				// Built after the switch to the account's locale, which names the country and the device.
				function () use ( $user, $passkey, $country, $ip, $families, $count, $place ): array {
					return array(
						'site'          => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
						'account'       => LoginEventFacts::login( $user ),
						'passkey_name'  => $passkey->label,
						'added'         => self::added_at( $passkey ),
						'ip'            => $ip,
						'country_code'  => strtolower( $country ),
						'location'      => self::location( $country, $place ),
						'device'        => self::device( $families ),
						'passkey_count' => $count,
						'passkeys_url'  => OriginAuth::saved_host_url( CustomerSurface::manage_url( $user, CustomerSurface::SECTION_PASSKEYS ) ),
						// Each message draws its own map, so each carries its own content id.
						'graphics'      => function () use ( $country, $place ): array {
							$map = null;
							if ( '' !== $country ) {
								$graphics = ( $this->graphics )();
								$map      = null !== $this->locations ? $graphics->focus_map( $country, $place['latitude_e4'] ?? null, $place['longitude_e4'] ?? null ) : null;
								$map      = $map ?? $graphics->highlight_map( $country );
							}

							return null !== $map ? array( EmailGraphics::MAP_SLOT => $map ) : array();
						},
					);
				},
				'passkey_added'
			);

			if ( ! $sent ) {
				Logger::log_warning( 'The passkey-added notification could not be sent.' );
			}
		}
	}

	/**
	 * The country of the request that registered the passkey, or '' when its address is not
	 * vouched for: an address a client can claim must not pick the country. Without
	 * the GeoIP consent the request has no country.
	 */
	private static function country(): string {
		$request = Request::instance();

		return $request->is_ip_vouched() ? $request->get_country() : '';
	}

	/** The credential's creation time, or '' when the record has no valid one. */
	private static function added_at( Passkey $passkey ): string {
		$timestamp = strtotime( $passkey->created_at . ' UTC' );

		return false === $timestamp ? '' : ReportFormat::datetime( $timestamp );
	}

	/**
	 * The parsed browser and operating system families, without the raw User-Agent.
	 *
	 * @param array{browser?: string, os?: string} $families
	 */
	private static function device( array $families ): string {
		$browser = (string) ( $families['browser'] ?? '' );
		$os      = (string) ( $families['os'] ?? '' );

		if ( '' !== $browser && '' !== $os ) {
			/* translators: 1: browser, 2: operating system. */
			return sprintf( __( '%1$s on %2$s', 'durabl' ), $browser, $os );
		}

		return '' !== $browser ? $browser : $os;
	}

	/**
	 * The city of the registering address, or null without one: the lookup is not available, the
	 * address is not vouched for, or the lookup found no city in the request's country.
	 *
	 * @return array{city: string, region: string, latitude_e4: ?int, longitude_e4: ?int}|null
	 */
	private function place( string $country, string $ip ): ?array {
		if ( null === $this->locations || '' === $country || '' === $ip ) {
			return null;
		}

		try {
			$location = $this->locations->locate( array( $ip ) )[ IpUtil::normalize( $ip ) ] ?? null;
		} catch ( \Throwable $throwable ) {
			return null;
		}
		if ( null === $location || $location['country'] !== $country ) {
			return null;
		}

		return array(
			'city'         => $location['city'],
			'region'       => $location['region'],
			'latitude_e4'  => $location['latitude_e4'],
			'longitude_e4' => $location['longitude_e4'],
		);
	}

	/**
	 * The place as the email names it: the city, the region and the country's name in the current
	 * locale, joined with ", "; '' when only the country's code is known.
	 *
	 * @param array{city: string, region: string, latitude_e4: ?int, longitude_e4: ?int}|null $place
	 */
	private static function location( string $country, ?array $place ): string {
		$name = self::country_name( $country );
		if ( '' === $name || null === $place ) {
			return $name;
		}

		return ReportFormat::place( $name, $place['city'], $place['region'] );
	}

	/**
	 * The country's name in the current locale, or '' when only its code is known.
	 */
	private static function country_name( string $country ): string {
		if ( 1 !== preg_match( '/^[A-Z]{2}$/D', $country ) ) {
			return '';
		}
		$name = ReportFormat::country( $country, get_locale() );

		return $name !== $country ? $name : '';
	}

	/**
	 * The account's email, and the address its email factor sends codes to when that
	 * differs. A session able to add a passkey can also change the account's email
	 * without confirmation, so the notice to `user_email` alone could land in the
	 * mailbox of whoever just added the passkey; the factor's address is the one that
	 * cannot be moved without a code.
	 *
	 * @return string[]
	 */
	private function recipients( \WP_User $user ): array {
		$recipients = array();

		foreach ( array( (string) $user->user_email, $this->two_factor->email_factor_address( $user->ID ) ) as $address ) {
			if ( '' === $address || ! (bool) is_email( $address ) ) {
				continue;
			}

			$recipients[ strtolower( $address ) ] = $recipients[ strtolower( $address ) ] ?? $address;
		}

		return array_values( $recipients );
	}
}
