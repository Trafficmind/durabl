<?php
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Durabl_Vendor_tFPDF's own properties and its Header()/Footer()/Error()/UTF8ToUTF16BE()/_UTF8toUTF16() overrides are camel case.

namespace Durabl\Plugin\Tools\SiteInformation\Report;

use Durabl\Plugin\Compat\Mb;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the site information report as an A4 PDF, in memory.
 *
 * The document is plain data built by {@see SiteReport}: a title, a meta line, an intro, a
 * footer line, a page label and sections of key/value rows, subtitles, tables and text.
 * The look follows the site information report design: a dark banner, 18 px-style section
 * titles, bordered tables with a shaded, centred head row and a grey label column. Every string is
 * printed as text; tFPDF interprets no markup, so nothing in a value can change the layout.
 *
 * **No file is written or included.** tFPDF's own `AddFont()` writes a generated PHP file
 * of font metrics next to the font when that folder is writable, and `include`s it on the
 * next call; its width table step does the same with a second file. A plugin folder is
 * usually writable, so the fonts are registered here instead, with metrics computed in
 * memory from the TrueType file on every render, and every path tFPDF builds for those
 * cache files points into `resources/fonts/unifont/`, a folder that does not exist: the
 * writes are skipped (tFPDF checks the folder is writable) and the includes find nothing.
 * The font folder is always the plugin's own, never a `FPDF_FONTPATH` another plugin may
 * define. The output goes to a string only (`Output( 'S' )`); the caller sends it.
 */
class ReportPdf extends \Durabl_Vendor_tFPDF {

	/** The PDF font family: Inter, as the admin screens use (static TrueType, OFL-1.1). */
	private const FAMILY = 'inter';

	/** Font files under `resources/fonts/`, by tFPDF style. */
	private const FONTS = array(
		''  => 'Inter-Regular.ttf',
		'B' => 'Inter-Bold.ttf',
	);

	/**
	 * Where tFPDF would cache metrics: a folder that must never exist, so its cache files
	 * are neither written nor included ({@see self::register_font()}).
	 */
	private const NO_CACHE_DIR = 'unifont/';

	private const MARGIN = 15.0;

	/** Horizontal cell padding, in millimetres. */
	private const PAD = 2.4;

	/** Body line height, in millimetres. */
	private const LINE = 4.2;

	/** Rows taller than this many lines are cut short, so a row never outgrows a page. */
	private const MAX_LINES = 40;

	private const TEXT    = array( 36, 37, 40 );
	private const MUTED   = array( 106, 107, 109 );
	private const RULE    = array( 240, 240, 240 );
	private const SHADE   = array( 248, 248, 249 );
	private const BANNER  = array( 36, 37, 40 );
	private const WHITE   = array( 255, 255, 255 );
	private const WARNING = array( 180, 83, 9 );

	/** The share of a label/value table's width the label column takes (280 of 802 px in the design). */
	private const LABEL_SHARE = 280 / 802;

	/** @var string */
	private $footer_text = '';

	/** @var string The page label, with `{page}` and tFPDF's `{nb}` alias in it. */
	private $page_label = '';

	/** @var string The running title of the pages after the first. */
	private $running_title = '';

	/**
	 * The columns of the table being printed, repeated at the top of every page it continues on.
	 *
	 * @var array<int, array{0: string, 1: float}>|null
	 */
	private $table_head = null;

	/**
	 * Render a document.
	 *
	 * @param array{title: string, meta: string, intro: string, footer: string, page_label: string, sections: array<int, array{title: string, blocks: array<int, array<string, mixed>>}>} $document
	 * @return string The PDF.
	 * @throws \RuntimeException When tFPDF refuses the document. The message is fixed:
	 *                           tFPDF's own can carry a file path.
	 */
	public static function render( array $document ): string {
		$pdf = new static();

		return $pdf->build( $document );
	}

	final public function __construct() {
		parent::__construct( 'P', 'mm', 'A4' );

		$this->fontpath = self::font_dir();
		$this->SetMargins( self::MARGIN, self::MARGIN, self::MARGIN );
		$this->SetAutoPageBreak( true, 18 );
		$this->AliasNbPages();
		foreach ( self::FONTS as $style => $file ) {
			$this->register_font( $style, $file );
		}
	}

	/** The bundled fonts' folder. */
	public static function font_dir(): string {
		return DURABL_PLUGIN_DIR . 'resources/fonts/';
	}

	/**
	 * The fatal error of tFPDF, without its message: it can name a file on this server.
	 *
	 * @param mixed $msg
	 * @return void
	 * @throws \RuntimeException Always.
	 */
	public function Error( $msg ) {
		unset( $msg );
		throw new \RuntimeException( 'The PDF could not be rendered.' );
	}

	/**
	 * UTF-8 to UTF-16BE, as tFPDF prints every text, with the byte order mark unless asked not to.
	 * Without mbstring the conversion runs in PHP ({@see self::to_utf16be()}).
	 *
	 * @param mixed $str    The UTF-8 text.
	 * @param mixed $setbom Whether to put the byte order mark first.
	 * @return string
	 */
	protected function UTF8ToUTF16BE( $str, $setbom = true ) {
		if ( $this->mbstring_available() ) {
			return parent::UTF8ToUTF16BE( $str, $setbom );
		}

		return ( true === (bool) $setbom ? "\xFE\xFF" : '' ) . $this->to_utf16be( (string) $str );
	}

	/**
	 * UTF-8 to UTF-16BE with the byte order mark, for the strings of the document information.
	 * Without mbstring the conversion runs in PHP ({@see self::to_utf16be()}).
	 *
	 * @param mixed $s The UTF-8 text.
	 * @return string
	 */
	protected function _UTF8toUTF16( $s ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- tFPDF's own name.
		if ( $this->mbstring_available() ) {
			return parent::_UTF8toUTF16( $s );
		}

		return "\xFE\xFF" . $this->to_utf16be( (string) $s );
	}

	/**
	 * Whether `mb_convert_encoding()` exists. A seam: a test subclass answers false to run the PHP conversion.
	 */
	protected function mbstring_available(): bool {
		return function_exists( 'mb_convert_encoding' );
	}

	/**
	 * The mbstring-free UTF-8 to UTF-16BE conversion: every code point as one 16-bit unit,
	 * or as a surrogate pair above U+FFFF. No byte order mark.
	 *
	 * @param string $utf8 Well-formed UTF-8.
	 * @return string
	 */
	public function to_utf16be( string $utf8 ): string {
		$out = '';
		foreach ( $this->UTF8StringToArray( $utf8 ) as $code_point ) {
			if ( $code_point > 0xFFFF ) {
				$code_point -= 0x10000;
				$out        .= pack( 'nn', 0xD800 | ( $code_point >> 10 ), 0xDC00 | ( $code_point & 0x3FF ) );
			} else {
				$out .= pack( 'n', $code_point );
			}
		}

		return $out;
	}

	/**
	 * The running title on every page after the first.
	 *
	 * @return void
	 */
	public function Header() {
		if ( $this->PageNo() < 2 ) {
			return;
		}
		$this->SetFont( self::FAMILY, '', 7.5 );
		$this->color( self::MUTED );
		$this->Cell( 0, 4, $this->running_title, 0, 1 );
		$this->rule();
		$this->Ln( 3 );
	}

	/**
	 * The footer line and the page number on every page.
	 *
	 * @return void
	 */
	public function Footer() {
		$this->SetY( -12 );
		$this->SetFont( self::FAMILY, '', 7.5 );
		$this->color( self::MUTED );
		$width = ( $this->w - 2 * self::MARGIN ) / 2;
		$this->Cell( $width, 4, $this->footer_text, 0, 0, 'L' );
		$this->Cell( $width, 4, str_replace( '{page}', (string) $this->PageNo(), $this->page_label ), 0, 0, 'R' );
	}

	/**
	 * The banner and title block, then every section.
	 *
	 * @param array{title: string, meta: string, intro: string, footer: string, page_label: string, sections: array<int, array{title: string, blocks: array<int, array<string, mixed>>}>} $document
	 */
	private function build( array $document ): string {
		$this->running_title = self::clean( $document['title'] . ' · ' . $document['meta'] );
		$this->footer_text   = self::clean( $document['footer'] );
		$this->page_label    = self::clean( $document['page_label'] );

		$this->AddPage();
		$this->SetFillColor( self::BANNER[0], self::BANNER[1], self::BANNER[2] );
		$this->Rect( 0, 0, $this->w, 16, 'F' );
		$this->SetXY( self::MARGIN, 4.5 );
		$this->SetFont( self::FAMILY, 'B', 13 );
		$this->color( self::WHITE );
		$this->Cell( 0, 7, 'Durabl', 0, 1 );

		$this->SetY( 24 );
		$this->SetFont( self::FAMILY, 'B', 20 );
		$this->color( self::TEXT );
		$this->Cell( 0, 10, self::clean( $document['title'] ), 0, 1 );
		$this->SetFont( self::FAMILY, '', 9.5 );
		$this->color( self::MUTED );
		$this->Cell( 0, 5, self::clean( $document['meta'] ), 0, 1 );
		$this->Ln( 1 );
		$this->MultiCell( 0, 4.6, self::clean( $document['intro'] ), 0, 'L' );
		$this->Ln( 6 );

		foreach ( $document['sections'] as $section ) {
			$this->section( $section );
		}

		return (string) $this->Output( 'S' );
	}

	/**
	 * A section heading and its blocks; a heading never sits alone at the foot of a page.
	 *
	 * @param array{title: string, blocks: array<int, array<string, mixed>>} $section
	 */
	private function section( array $section ): void {
		$this->keep_with_next();
		$this->SetFont( self::FAMILY, 'B', 14 );
		$this->color( self::TEXT );
		$this->Cell( 0, 7, self::clean( $section['title'] ), 0, 1 );
		$this->Ln( 2.7 );

		foreach ( $section['blocks'] as $block ) {
			$this->block( $block );
		}
	}

	/** Start a new page when too little room is left for a heading and its first rows. */
	private function keep_with_next(): void {
		if ( $this->GetY() > $this->PageBreakTrigger - 30 ) {
			$this->AddPage();
		}
	}

	/**
	 * One block: `pairs`, `table`, `text` or `warning`. Anything else prints nothing.
	 *
	 * @param array<string, mixed> $block
	 */
	private function block( array $block ): void {
		$type = isset( $block['type'] ) ? $block['type'] : '';
		if ( 'pairs' === $type ) {
			$rows = array();
			foreach ( (array) ( $block['rows'] ?? array() ) as $row ) {
				$row    = (array) $row;
				$rows[] = array( (string) ( $row[0] ?? '' ), (string) ( $row[1] ?? '' ) );
			}
			$this->pairs( $rows );
			return;
		}
		if ( 'table' === $type ) {
			$columns = array();
			foreach ( (array) ( $block['columns'] ?? array() ) as $column ) {
				$column    = (array) $column;
				$columns[] = array( (string) ( $column[0] ?? '' ), max( 0.1, (float) ( $column[1] ?? 1 ) ) );
			}
			$rows = array();
			foreach ( (array) ( $block['rows'] ?? array() ) as $row ) {
				$rows[] = array_map( 'strval', array_values( (array) $row ) );
			}
			$this->table( $columns, $rows );
			return;
		}
		if ( 'subtitle' === $type ) {
			$this->keep_with_next();
			$this->SetFont( self::FAMILY, 'B', 11 );
			$this->color( self::TEXT );
			$this->Cell( 0, 6, self::clean( (string) ( $block['text'] ?? '' ) ), 0, 1 );
			$this->Ln( 2.7 );
			return;
		}
		if ( 'text' === $type || 'warning' === $type ) {
			$this->SetFont( self::FAMILY, '', 8.5 );
			$this->color( 'warning' === $type ? self::WARNING : self::MUTED );
			$this->MultiCell( 0, self::LINE, self::clean( (string) ( $block['text'] ?? '' ) ) );
			$this->Ln( 4 );
		}
	}

	/**
	 * Key/value rows: the label on the left, the value beside it.
	 *
	 * @param array<int, array{0: string, 1: string}> $rows
	 */
	private function pairs( array $rows ): void {
		$width  = $this->w - 2 * self::MARGIN;
		$widths = array( $width * self::LABEL_SHARE, $width * ( 1 - self::LABEL_SHARE ) );
		foreach ( $rows as $row ) {
			$this->row( $widths, array( $row[0], $row[1] ), array( self::MUTED, self::TEXT ), '', 'L' );
		}
		$this->Ln( 5 );
	}

	/**
	 * A table with a header row, repeated on every page it continues on.
	 *
	 * @param array<int, array{0: string, 1: float}> $columns label and relative width
	 * @param array<int, array<int, string>>         $rows
	 */
	private function table( array $columns, array $rows ): void {
		if ( array() === $columns ) {
			return;
		}
		$this->table_head = $columns;
		$this->table_header();
		$widths = $this->column_widths( $columns );
		$colors = array_fill( 0, count( $columns ), self::TEXT );
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( array_keys( $columns ) as $index ) {
				$cells[] = $row[ $index ] ?? '';
			}
			$this->row( $widths, $cells, $colors, '', 'L' );
		}
		$this->table_head = null;
		$this->Ln( 5 );
	}

	private function table_header(): void {
		if ( null === $this->table_head ) {
			return;
		}
		$widths = $this->column_widths( $this->table_head );
		$labels = array();
		foreach ( $this->table_head as $column ) {
			$labels[] = $column[0];
		}
		$this->row( $widths, $labels, array_fill( 0, count( $labels ), self::TEXT ), 'B', 'C' );
	}

	/**
	 * The columns' widths in millimetres, shared out by their relative widths.
	 *
	 * @param array<int, array{0: string, 1: float}> $columns
	 * @return array<int, float>
	 */
	private function column_widths( array $columns ): array {
		$total = 0.0;
		foreach ( $columns as $column ) {
			$total += $column[1];
		}
		$width  = $this->w - 2 * self::MARGIN;
		$widths = array();
		foreach ( $columns as $column ) {
			$widths[] = $width * $column[1] / $total;
		}

		return $widths;
	}

	/**
	 * One row of cells that wrap, all as tall as the tallest; a row that would cross the
	 * page break starts a new page, under the current table's header again.
	 *
	 * @param array<int, float>                 $widths
	 * @param array<int, string>                $cells
	 * @param array<int, array<int, int>>       $colors
	 * @param string                            $style  '' or 'B' (a table header)
	 * @param string                            $align  'L' or 'C' (the header's centred labels)
	 */
	private function row( array $widths, array $cells, array $colors, string $style, string $align ): void {
		$size = 'B' === $style ? 8 : 8.5;
		$this->SetFont( self::FAMILY, $style, $size );
		$lines = 1;
		foreach ( $cells as $index => $text ) {
			// MultiCell() wraps inside its own cell margin on both sides.
			$wrap            = $widths[ $index ] - 2 * self::PAD - 2 * (float) $this->cMargin;
			$cells[ $index ] = $this->fit( $wrap, self::clean( $text ) );
			$lines           = max( $lines, $this->line_count( $wrap, $cells[ $index ] ) );
		}
		$height = $lines * self::LINE + 3.4;

		if ( $this->GetY() + $height > $this->PageBreakTrigger ) {
			$this->AddPage();
			if ( '' === $style ) {
				$this->table_header();
				$this->SetFont( self::FAMILY, $style, $size );
			}
		}

		$x = self::MARGIN;
		$y = $this->GetY();
		// Every row draws its own 1 px border; neighbours share an edge, so the table reads as one box.
		$this->SetDrawColor( self::RULE[0], self::RULE[1], self::RULE[2] );
		$this->SetLineWidth( 0.2 );
		if ( 'B' === $style ) {
			$this->SetFillColor( self::SHADE[0], self::SHADE[1], self::SHADE[2] );
			$this->Rect( $x, $y, array_sum( $widths ), $height, 'DF' );
		} else {
			$this->Rect( $x, $y, array_sum( $widths ), $height, 'D' );
		}
		foreach ( $cells as $index => $text ) {
			$this->color( $colors[ $index ] );
			$this->SetXY( $x + self::PAD, $y + 1.7 );
			$this->MultiCell( $widths[ $index ] - 2 * self::PAD, self::LINE, $text, 0, $align );
			$x += $widths[ $index ];
		}
		$this->SetXY( self::MARGIN, $y + $height );
	}

	/**
	 * The number of lines `MultiCell()` wraps `$text` into at `$width`, at the current font:
	 * words wrap at spaces, a word wider than the cell breaks between characters.
	 */
	private function line_count( float $width, string $text ): int {
		$count = 0;
		foreach ( explode( "\n", $text ) as $paragraph ) {
			$count += $this->paragraph_lines( $width, $paragraph );
		}

		return max( 1, $count );
	}

	private function paragraph_lines( float $width, string $paragraph ): int {
		$lines = 1;
		$used  = 0.0;
		$space = $this->text_width( ' ' );
		foreach ( explode( ' ', $paragraph ) as $word ) {
			$word_width = $this->text_width( $word );
			if ( $word_width > $width ) {
				// MultiCell breaks a long word where it stops fitting.
				foreach ( (array) preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
					$char_width = $this->text_width( (string) $char );
					if ( $used + $char_width > $width ) {
						++$lines;
						$used = 0.0;
					}
					$used += $char_width;
				}
				$used += $space;
				continue;
			}
			if ( $used > 0 && $used + $word_width > $width ) {
				++$lines;
				$used = 0.0;
			}
			$used += $word_width + $space;
		}

		return $lines;
	}

	/** `$text` cut short with an ellipsis when it would wrap into more than {@see self::MAX_LINES} lines. */
	private function fit( float $width, string $text ): string {
		if ( $this->line_count( $width, $text ) <= self::MAX_LINES ) {
			return $text;
		}
		$chars = (array) preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$keep  = count( $chars );
		do {
			$keep = (int) floor( $keep * 0.8 );
			$cut  = implode( '', array_slice( $chars, 0, $keep ) ) . '…';
		} while ( $keep > 0 && $this->line_count( $width, $cut ) > self::MAX_LINES );

		return $cut;
	}

	/**
	 * The width of `$text` at the current font, in millimetres. tFPDF declares no return
	 * type; for a font registered here it is always a number.
	 */
	private function text_width( string $text ): float {
		$width = $this->GetStringWidth( $text );

		return is_numeric( $width ) ? (float) $width : 0.0;
	}

	private function rule(): void {
		$this->SetDrawColor( self::RULE[0], self::RULE[1], self::RULE[2] );
		$y = $this->GetY();
		$this->Line( self::MARGIN, $y, $this->w - self::MARGIN, $y );
	}

	/**
	 * Set the text colour.
	 *
	 * @param array<int, int> $rgb
	 */
	private function color( array $rgb ): void {
		$this->SetTextColor( $rgb[0], $rgb[1], $rgb[2] );
	}

	/**
	 * Register a bundled TrueType font the way `AddFont()` would, with the metrics computed
	 * in memory and the cache paths pointing at {@see self::NO_CACHE_DIR}.
	 */
	private function register_font( string $style, string $file ): void {
		$path = $this->fontpath . $file;
		$ttf  = new \Durabl_Vendor_TTFontFile();
		$ttf->getMetrics( $path );

		$key                 = self::FAMILY . $style;
		$this->fonts[ $key ] = array(
			'i'           => count( $this->fonts ) + 1,
			'type'        => 'TTF',
			'name'        => (string) preg_replace( '/[ ()]/', '', (string) $ttf->fullName ),
			'desc'        => array(
				'Ascent'       => round( $ttf->ascent ),
				'Descent'      => round( $ttf->descent ),
				'CapHeight'    => round( $ttf->capHeight ),
				'Flags'        => $ttf->flags,
				'FontBBox'     => '[' . round( $ttf->bbox[0] ) . ' ' . round( $ttf->bbox[1] ) . ' ' . round( $ttf->bbox[2] ) . ' ' . round( $ttf->bbox[3] ) . ']',
				'ItalicAngle'  => $ttf->italicAngle,
				'StemV'        => round( $ttf->stemV ),
				'MissingWidth' => round( $ttf->defaultWidth ),
			),
			'up'          => round( $ttf->underlinePosition ),
			'ut'          => round( $ttf->underlineThickness ),
			'cw'          => $ttf->charWidths,
			'ttffile'     => $path,
			'fontkey'     => $key,
			// The page-number alias needs the digits; the rest of the subset is what the text uses.
			'subset'      => range( 0, 57 ),
			'unifilename' => $this->fontpath . self::NO_CACHE_DIR . strtolower( basename( $file, '.ttf' ) ),
		);
		$this->FontFiles[ $key ]  = array(
			'length1' => (int) filesize( $path ),
			'type'    => 'TTF',
			'ttffile' => $path,
		);
		$this->FontFiles[ $file ] = array( 'type' => 'TTF' );
	}

	/**
	 * Valid UTF-8 without control characters (a tab becomes a space, a line break stays).
	 */
	private static function clean( string $text ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = Mb::scrub( $text, 'UTF-8' );
		}
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $text );

		return (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text );
	}
}
