<?php
/**
 * Odoslanie e-mailu jadra cez wp_mail.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * E-mail cez wp_mail (SMTP pluginy a filtre WordPressu ostávajú funkčné).
 */
final class Mail implements \Prenota\Core\Port\MailTransport {

	/**
	 * Odošle e-mail.
	 *
	 * @param string|string[] $to          Príjemca alebo príjemcovia.
	 * @param string          $subject     Predmet.
	 * @param string          $body        Telo.
	 * @param string[]        $headers     Hlavičky.
	 * @param string[]        $attachments Cesty k prílohám.
	 */
	public function send( string|array $to, string $subject, string $body, array $headers = array(), array $attachments = array() ): bool {
		return (bool) wp_mail( $to, $subject, $body, $headers, $attachments );
	}
}
