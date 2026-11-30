<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;

defined( 'ABSPATH' ) || exit;

/**
 * The Public Suffix List as a lookup: which part of a hostname is shared by independent
 * registrants (`com`, `co.uk`, `github.io`), and therefore which part is the registrable
 * domain one owner controls.
 *
 * **Pure.** No download, no option, no file: the list arrives as text and leaves as
 * answers, so the same object serves the built-in fallback, a stored download and a
 * candidate under evaluation side by side. Where the text comes from is
 * `Service\PublicSuffixListService`'s business.
 *
 * **The algorithm is the list's own** (https://github.com/publicsuffix/list/wiki/Format):
 * an exception rule (`!www.ck`) prevails over every other match, otherwise the matching
 * rule with the most labels wins, and when nothing matches the implicit rule `*` makes
 * the last label the suffix. Taking the last two labels is not an approximation of
 * this — it answers `co.uk` for `example.co.uk`, an RP ID every browser refuses.
 *
 * **Stored and matched in ASCII.** Browsers serialise an internationalised host as
 * punycode, and that is what `WebOrigin` parses, while the list writes those rules in
 * Unicode. Rules are converted once, when the text is normalised, through WordPress's
 * own encoder (`WpOrg\Requests\IdnaEncoder`, `Requests_IDNAEncoder` before 6.2), so
 * nothing here needs `ext-intl`.
 */
final class PublicSuffixList {

	/** A complete upstream list ends with this marker; a truncated download does not. */
	public const END_MARKER = '===END PRIVATE DOMAINS===';

	/** Where upstream's private section — suffixes an operator, not a registry, runs — starts. */
	public const PRIVATE_MARKER = '===BEGIN PRIVATE DOMAINS===';

	/** Fewer rules than this is not the list, whatever it parses as (upstream: ~10,000). */
	public const MIN_RULES = 5000;

	/**
	 * Rules a genuine list always holds — an ordinary suffix, a multi-label one, a
	 * wildcard, an exception and a private-section entry — so a list that lost a section
	 * or a rule type to a parsing slip is refused rather than stored.
	 */
	public const SENTINELS = array( 'com', 'co.uk', '*.ck', '!www.ck', 'github.io' );

	/**
	 * What resolution uses until a full list has been downloaded — the model Wordfence
	 * uses: a short list in code, the full one fetched by each site.
	 *
	 * A selection, not an excerpt: the common generic top-level domains and the
	 * second-level registries of the larger country codes, where taking a host's last two
	 * labels would otherwise answer a public suffix (`co.uk`, `com.au`, `co.jp`) and hand
	 * the browser an RP ID it refuses. Every entry is an ICANN-section rule of the
	 * upstream list. Anything it misses resolves through the implicit `*` rule, which is
	 * right for a single-label suffix and too broad for an unlisted multi-label one —
	 * the gap the download closes before the first registration.
	 *
	 * Whitespace-separated rules, one string rather than an array with a line per rule.
	 */
	public const FALLBACK_RULES = '
com net org edu gov mil int info biz name pro mobi
app dev page blog shop store site online tech cloud xyz io ai me co tv cc
eu us ca mx br ar cl pe uk ie fr de it es pt nl be lu ch at pl cz sk hu ro bg gr se
no dk fi is ee lv lt ua tr il ae sa in cn hk tw jp kr sg my th vn ph id au nz ng ke
eg
ac.uk co.uk gov.uk ltd.uk me.uk net.uk nhs.uk org.uk plc.uk police.uk *.sch.uk
com.au net.au org.au edu.au gov.au asn.au id.au
co.nz net.nz org.nz ac.nz govt.nz school.nz
co.jp ne.jp or.jp ac.jp go.jp ed.jp gr.jp lg.jp
co.kr or.kr ne.kr ac.kr go.kr re.kr pe.kr
co.in net.in org.in ac.in edu.in gov.in res.in firm.in gen.in ind.in
com.cn net.cn org.cn edu.cn gov.cn ac.cn
com.hk net.hk org.hk edu.hk gov.hk idv.hk
com.tw net.tw org.tw edu.tw gov.tw idv.tw
com.sg net.sg org.sg edu.sg gov.sg
com.my net.my org.my edu.my gov.my
co.th in.th ac.th go.th or.th
com.vn net.vn org.vn edu.vn gov.vn
com.ph net.ph org.ph edu.ph gov.ph
co.id or.id ac.id go.id web.id
co.za org.za net.za edu.za gov.za web.za
com.ng org.ng gov.ng edu.ng
co.ke or.ke ac.ke go.ke
com.eg org.eg edu.eg gov.eg
co.il org.il ac.il gov.il net.il
com.tr net.tr org.tr edu.tr gov.tr
com.sa net.sa org.sa edu.sa gov.sa
co.ae net.ae org.ae ac.ae gov.ae
com.br net.br org.br edu.br gov.br
com.mx net.mx org.mx edu.mx gob.mx
com.ar net.ar org.ar edu.ar gob.ar
com.pe net.pe org.pe edu.pe gob.pe
com.ua net.ua org.ua edu.ua gov.ua in.ua
com.pl net.pl org.pl edu.pl gov.pl
co.at or.at ac.at gv.at
com.gr net.gr org.gr edu.gr gov.gr
com.pt org.pt edu.pt gov.pt
com.es org.es nom.es gob.es edu.es
co.hu
';

	/**
	 * Every rule as normalised text, wildcards and exceptions included.
	 *
	 * @var array<string, true>
	 */
	private $rules;

	/**
	 * Encodes one internationalised label to ASCII, null when it cannot.
	 *
	 * @var callable(string): ?string
	 */
	private $to_ascii;

	/**
	 * Use {@see self::from_normalized()}.
	 *
	 * @param array<string, true>      $rules
	 * @param callable(string): ?string $to_ascii
	 */
	private function __construct( array $rules, callable $to_ascii ) {
		$this->rules    = $rules;
		$this->to_ascii = $to_ascii;
	}

	/**
	 * A lookup over rules already normalised by {@see self::normalize()}.
	 *
	 * @param callable(string): ?string|null $to_ascii Label encoder; WordPress's by default.
	 */
	public static function from_normalized( string $rules, ?callable $to_ascii = null ): self {
		$set = array();

		foreach ( explode( "\n", $rules ) as $rule ) {
			if ( '' !== $rule ) {
				$set[ $rule ] = true;
			}
		}

		return new self( $set, $to_ascii ?? array( self::class, 'ascii_label' ) );
	}

	/** The built-in list, {@see self::FALLBACK_RULES}. */
	public static function fallback(): self {
		$rules = preg_split( '/\s+/', trim( self::FALLBACK_RULES ) );

		return new self( array_fill_keys( false === $rules ? array() : $rules, true ), array( self::class, 'ascii_label' ) );
	}

	/**
	 * Read an upstream list and decide whether it is one.
	 *
	 * `private` is the private section's rules alone, normalised the same way: passkeys
	 * use the whole list (a browser does), a Whois lookup the ICANN section only (a
	 * registry holds `github.io`, never `user.github.io`).
	 *
	 * @param callable(string): ?string|null $to_ascii Label encoder; WordPress's by default.
	 * @return array{rules: string, count: int, version: ?string, private: string}|null Null
	 *         when the text is not a complete, plausible list.
	 */
	public static function parse( string $raw, ?callable $to_ascii = null ): ?array {
		if ( false === strpos( $raw, self::END_MARKER ) ) {
			return null;
		}

		$rules = self::normalize( $raw, $to_ascii );

		if ( null === $rules ) {
			return null;
		}

		$set = array_flip( explode( "\n", $rules ) );

		if ( count( $set ) < self::MIN_RULES ) {
			return null;
		}

		foreach ( self::SENTINELS as $sentinel ) {
			if ( ! isset( $set[ $sentinel ] ) ) {
				return null;
			}
		}

		$start   = strpos( $raw, self::PRIVATE_MARKER );
		$private = false === $start ? '' : self::normalize( (string) substr( $raw, $start ), $to_ascii );

		return array(
			'rules'   => $rules,
			'count'   => count( $set ),
			'version' => self::version( $raw ),
			'private' => (string) $private,
		);
	}

	/**
	 * The rules of a list as one canonical string: one rule per line, lower-cased, ASCII,
	 * de-duplicated and sorted — so two lists that differ only in comments, order or
	 * spelling of an internationalised rule compare equal.
	 *
	 * A line contributes its first whitespace-delimited token; comments and blank lines
	 * contribute nothing. A rule that cannot be encoded, or is not a hostname with an
	 * optional leading `*.` or `!`, is skipped rather than guessed at.
	 *
	 * @param callable(string): ?string|null $to_ascii Label encoder; WordPress's by default.
	 * @return string|null Null for text that is not UTF-8.
	 */
	public static function normalize( string $raw, ?callable $to_ascii = null ): ?string {
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return null;
		}

		$to_ascii = $to_ascii ?? array( self::class, 'ascii_label' );
		$rules    = array();

		// UTF-8 mode, or `\R` also matches the byte 0x85 inside a multi-byte character
		// (`公` is E5 85 AC) and cuts that rule in two — `公司.cn` would be lost.
		$lines = preg_split( '/\R/u', $raw );

		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( $line );

			if ( '' === $line || 0 === strpos( $line, '//' ) ) {
				continue;
			}

			$tokens = preg_split( '/\s+/u', $line );
			$rule   = self::normalize_rule( false === $tokens ? '' : $tokens[0], $to_ascii );

			if ( null !== $rule ) {
				$rules[ $rule ] = true;
			}
		}

		$rules = array_keys( $rules );
		sort( $rules, SORT_STRING );

		return implode( "\n", $rules );
	}

	/** The `// VERSION:` stamp upstream writes into the header, if the text carries one. */
	public static function version( string $raw ): ?string {
		return 1 === preg_match( '#^// VERSION: (\S{1,64})#m', $raw, $matches ) ? $matches[1] : null;
	}

	/**
	 * The registrable domain of `$host` — its public suffix plus one label — or `''` when
	 * it has none: the host is itself a public suffix, a single label, or an IP literal.
	 */
	public function registrable_domain( string $host ): string {
		$labels = $this->labels( $host );

		if ( null === $labels ) {
			return '';
		}

		$suffix_length = $this->suffix_length( $labels );

		if ( $suffix_length >= count( $labels ) ) {
			return '';
		}

		return implode( '.', array_slice( $labels, -( $suffix_length + 1 ) ) );
	}

	/**
	 * Whether `$name` is a public suffix under this list — what a browser refuses as an
	 * RP ID. A single label and an IP literal answer true: neither has a registrable
	 * domain to share.
	 */
	public function is_public_suffix( string $name ): bool {
		return '' === $this->registrable_domain( $name );
	}

	/**
	 * How many trailing labels form the public suffix.
	 *
	 * @param string[] $labels
	 */
	private function suffix_length( array $labels ): int {
		$count = count( $labels );

		// An exception prevails over every other match, so it is looked for across the
		// whole name first. `!www.ck` excepts `www.ck` from `*.ck`: the suffix is the
		// exception minus its leftmost label.
		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $this->rules[ '!' . implode( '.', array_slice( $labels, $i ) ) ] ) ) {
				return $count - $i - 1;
			}
		}

		// Otherwise the rule with the most labels: walking from the longest candidate,
		// the first exact or wildcard hit is it.
		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $this->rules[ implode( '.', array_slice( $labels, $i ) ) ] ) ) {
				return $count - $i;
			}

			if ( $i + 1 < $count && isset( $this->rules[ '*.' . implode( '.', array_slice( $labels, $i + 1 ) ) ] ) ) {
				return $count - $i;
			}
		}

		// The implicit rule `*`: an unlisted top-level label is a suffix on its own.
		return 1;
	}

	/**
	 * The host as ASCII labels, or null for a name that has no suffix structure.
	 *
	 * @return string[]|null
	 */
	private function labels( string $host ): ?array {
		$host = WebOrigin::normalize_host( $host );

		if ( '' === $host || false === strpos( $host, '.' ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return null;
		}

		$labels = explode( '.', $host );

		foreach ( $labels as $index => $label ) {
			if ( '' === $label ) {
				return null;
			}

			if ( 1 === preg_match( '/[^\x00-\x7F]/', $label ) ) {
				$ascii = ( $this->to_ascii )( mb_strtolower( $label, 'UTF-8' ) );

				if ( null === $ascii || '' === $ascii ) {
					return null;
				}

				$labels[ $index ] = strtolower( $ascii );
			}
		}

		return $labels;
	}

	/**
	 * One rule token as stored, or null when it is not a usable rule.
	 *
	 * @param callable(string): ?string $to_ascii
	 */
	private static function normalize_rule( string $token, callable $to_ascii ): ?string {
		$token  = mb_strtolower( $token, 'UTF-8' );
		$prefix = '';

		if ( 0 === strpos( $token, '!' ) ) {
			$prefix = '!';
		} elseif ( 0 === strpos( $token, '*.' ) ) {
			$prefix = '*.';
		}

		$labels = explode( '.', (string) substr( $token, strlen( $prefix ) ) );

		foreach ( $labels as $index => $label ) {
			if ( 1 === preg_match( '/[^\x00-\x7F]/', $label ) ) {
				$label = $to_ascii( $label );

				if ( null === $label ) {
					return null;
				}

				$labels[ $index ] = strtolower( $label );
			}
		}

		$name = implode( '.', $labels );

		return 1 === preg_match( '/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/', $name ) ? $prefix . $name : null;
	}

	/**
	 * One label to its ASCII form through WordPress's IDNA encoder, or null when it cannot
	 * be encoded (or the encoder is not loaded, which leaves that rule out rather than
	 * matching it as Unicode against a punycode host).
	 */
	public static function ascii_label( string $label ): ?string {
		// WordPress before 6.2 bundles Requests 1.x, whose encoder has the PSR-0 name. It is
		// asked only when the 2.x one is absent: from 6.2 on, loading the old name raises a
		// deprecation.
		$encoder = class_exists( '\WpOrg\Requests\IdnaEncoder' ) ? '\WpOrg\Requests\IdnaEncoder' : '\Requests_IDNAEncoder';
		if ( '\Requests_IDNAEncoder' === $encoder && ! class_exists( $encoder ) ) {
			return null;
		}

		try {
			return $encoder::encode( $label );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
