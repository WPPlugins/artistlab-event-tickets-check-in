<?php
/**
 * FPDF with a footer on every page (loaded only when a PDF is made).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FPDF' ) ) {
	require_once BFES_DIR . '/assets/vendor/fpdf/fpdf.php';
}

class BFES_PDF extends FPDF {

	/** @var string[] Footer lines, already in Windows-1252. */
	public $bfes_footer = array();

	/** @var int[] RGB of the line above the footer. */
	public $bfes_line = array( 200, 164, 106 );

	/** @var int[] RGB of the footer text. */
	public $bfes_text = array( 111, 90, 82 );

	public function Footer() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName -- FPDF's name.
		$lines = $this->bfes_footer;
		$y     = 297 - 12 - 4 * count( $lines );
		$this->SetDrawColor( $this->bfes_line[0], $this->bfes_line[1], $this->bfes_line[2] );
		$this->Line( 20, $y - 2, 190, $y - 2 );
		$this->SetTextColor( $this->bfes_text[0], $this->bfes_text[1], $this->bfes_text[2] );
		$this->SetFont( 'Helvetica', '', 7.5 );
		foreach ( $lines as $i => $line ) {
			$this->SetXY( 20, $y + 4 * $i );
			$this->Cell( 170, 4, $line, 0, 0, 'C' );
		}
		$this->SetXY( 20, 289 );
		$this->Cell( 170, 4, $this->PageNo() . ' / {nb}', 0, 0, 'R' );
	}
}
