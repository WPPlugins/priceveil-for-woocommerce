<?php
/**
 * Branded HTML email helper: wraps every PriceVeil email in the store's own
 * WooCommerce email template (header, colors, footer), so quote emails look
 * like the shop's order emails — not like plain-text server mail. Falls back
 * to text when WooCommerce's mailer is unavailable (never loses a message).
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Support;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	/**
	 * Send one branded email.
	 *
	 * @param string   $to        Recipient.
	 * @param string   $subject   Subject line.
	 * @param string   $heading   Heading inside the WooCommerce template.
	 * @param string   $html_body Pre-escaped HTML body (paragraphs/tables).
	 * @param string[] $headers   Extra headers (e.g. Reply-To).
	 * @return bool Whether the site's mail transport accepted it. Both routes
	 *              answer: WC_Emails::send() returns WC_Email::send(), which
	 *              returns wp_mail()'s own bool. Throwing that away is how a
	 *              shop with broken SMTP came to show a quote marked sent, a
	 *              success toast, and a customer who heard nothing.
	 */
	public static function send( string $to, string $subject, string $heading, string $html_body, array $headers = array() ): bool {
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer  = WC()->mailer();
			$wrapped = $mailer->wrap_message( $heading, $html_body );
			return (bool) $mailer->send( $to, $subject, $wrapped, array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), $headers ) );
		}
		return (bool) wp_mail( $to, $subject, wp_strip_all_tags( str_replace( array( '</p>', '<br>' ), "\n", $html_body ) ), $headers );
	}

	/**
	 * A line-items table matching WooCommerce email styling.
	 *
	 * @param array<int,array{0:string,1:string}> $rows  Label => value rows (pre-escaped).
	 * @param string                              $label Column header for the first column.
	 */
	public static function table( array $rows, string $label = '' ): string {
		$html = '<table cellspacing="0" cellpadding="8" border="1" style="width:100%;border:1px solid #e4e4e4;border-collapse:collapse;margin:0 0 16px;">';
		if ( '' !== $label ) {
			$html .= '<thead><tr><th scope="col" style="text-align:left;border:1px solid #e4e4e4;">' . esc_html( $label ) . '</th><th scope="col" style="text-align:right;border:1px solid #e4e4e4;"></th></tr></thead>';
		}
		$html .= '<tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr><td style="text-align:left;border:1px solid #e4e4e4;">' . $row[0] . '</td><td style="text-align:right;border:1px solid #e4e4e4;">' . $row[1] . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * A prominent call-to-action button (email-safe markup).
	 *
	 * @param string $url   Target URL.
	 * @param string $label Button text.
	 */
	public static function button( string $url, string $label ): string {
		return '<p style="margin:20px 0;"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#5a3bd0;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 28px;border-radius:6px;">' . esc_html( $label ) . '</a></p>';
	}
}
