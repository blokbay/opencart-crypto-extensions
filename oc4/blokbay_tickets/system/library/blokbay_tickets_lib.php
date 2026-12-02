<?php
/**
 * Revenue shares of an event (organizer, venue, partners) and EVM wallet checks (EIP-55) for the Blokbay crypto tickets extension.
 * Pure logic, no OpenCart classes: unit-testable on its own. Same rules and rounding as the Blokbay Crypto Tickets plugin for WooCommerce.
 *
 * @author  Blokbay
 * @license MIT
 */

/**
 * Wallet helpers.
 */
if (!class_exists('BlokbayTicketsWallet', false)) {
final class BlokbayTicketsWallet {

	/**
	 * Round constants of Keccak-f[1600], as [high 32 bits, low 32 bits].
	 *
	 * @var array
	 */
	private static $rc = array(
		array( 0x00000000, 0x00000001 ), array( 0x00000000, 0x00008082 ), array( 0x80000000, 0x0000808A ), array( 0x80000000, 0x80008000 ),
		array( 0x00000000, 0x0000808B ), array( 0x00000000, 0x80000001 ), array( 0x80000000, 0x80008081 ), array( 0x80000000, 0x00008009 ),
		array( 0x00000000, 0x0000008A ), array( 0x00000000, 0x00000088 ), array( 0x00000000, 0x80008009 ), array( 0x00000000, 0x8000000A ),
		array( 0x00000000, 0x8000808B ), array( 0x80000000, 0x0000008B ), array( 0x80000000, 0x00008089 ), array( 0x80000000, 0x00008003 ),
		array( 0x80000000, 0x00008002 ), array( 0x80000000, 0x00000080 ), array( 0x00000000, 0x0000800A ), array( 0x80000000, 0x8000000A ),
		array( 0x80000000, 0x80008081 ), array( 0x80000000, 0x00008080 ), array( 0x00000000, 0x80000001 ), array( 0x80000000, 0x80008008 ),
	);

	/**
	 * Rotation offsets, indexed by x + 5 * y.
	 *
	 * @var int[]
	 */
	private static $rot = array( 0, 1, 62, 28, 27, 36, 44, 6, 55, 20, 3, 10, 43, 25, 39, 41, 45, 15, 21, 8, 18, 2, 61, 56, 14 );

	/**
	 * Checks an EVM address and returns it in EIP-55 form, or an empty string when it is not valid.
	 * All lowercase or all uppercase addresses are accepted (no checksum to check); mixed case must match the checksum.
	 * The zero address is refused.
	 *
	 * @param mixed $value Address typed by a person.
	 * @return string
	 */
	public static function normalize( $value ) {
		$s = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '/^0x[0-9a-fA-F]{40}$/', $s ) ) {
			return '';
		}
		$hex = substr( $s, 2 );
		if ( '' === ltrim( $hex, '0' ) ) {
			return '';
		}
		$sum   = self::checksum( $s );
		$mixed = preg_match( '/[a-f]/', $hex ) && preg_match( '/[A-F]/', $hex );
		if ( $mixed && $sum !== $s ) {
			return '';
		}
		return $sum;
	}

	/**
	 * Why an address is not accepted: '' when valid, 'empty', 'format', 'checksum' or 'zero'.
	 *
	 * @param mixed $value Address typed by a person.
	 * @return string
	 */
	public static function problem( $value ) {
		$s = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $s ) {
			return 'empty';
		}
		if ( ! preg_match( '/^0x[0-9a-fA-F]{40}$/', $s ) ) {
			return 'format';
		}
		if ( '' === ltrim( substr( $s, 2 ), '0' ) ) {
			return 'zero';
		}
		return '' === self::normalize( $s ) ? 'checksum' : '';
	}

	/**
	 * EIP-55 form of a valid address.
	 *
	 * @param string $address 0x followed by 40 hex characters.
	 * @return string
	 */
	public static function checksum( $address ) {
		$low  = strtolower( substr( (string) $address, 2 ) );
		$hash = self::keccak256( $low );
		$out  = '0x';
		for ( $i = 0; $i < 40; $i++ ) {
			$c    = $low[ $i ];
			$out .= ( ctype_alpha( $c ) && hexdec( $hash[ $i ] ) >= 8 ) ? strtoupper( $c ) : $c;
		}
		return $out;
	}

	/**
	 * Same wallet, whatever the letter case.
	 *
	 * @param string $a First address.
	 * @param string $b Second address.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		return '' !== (string) $a && strtolower( (string) $a ) === strtolower( (string) $b );
	}

	/**
	 * Keccak-256 (the hash used by Ethereum, padding 0x01, not SHA3-256) of a byte string, as 64 hex characters.
	 * Lanes are kept as two 32-bit halves so that the code works the same on every PHP build.
	 *
	 * @param string $data Bytes.
	 * @return string
	 */
	public static function keccak256( $data ) {
		$rate = 136;
		$data = (string) $data;
		$pad  = $rate - ( strlen( $data ) % $rate );
		$data .= ( 1 === $pad ) ? chr( 0x81 ) : chr( 0x01 ) . str_repeat( chr( 0 ), $pad - 2 ) . chr( 0x80 );
		$st = array_fill( 0, 25, array( 0, 0 ) );
		foreach ( str_split( $data, $rate ) as $block ) {
			for ( $i = 0; $i < 17; $i++ ) {
				$w           = unpack( 'V2', substr( $block, $i * 8, 8 ) );
				$st[ $i ][1] ^= $w[1];
				$st[ $i ][0] ^= $w[2];
			}
			$st = self::permute( $st );
		}
		$out = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$out .= pack( 'V2', $st[ $i ][1], $st[ $i ][0] );
		}
		return bin2hex( $out );
	}

	/**
	 * Rotates a 64-bit lane left.
	 *
	 * @param array $l Lane [hi, lo].
	 * @param int   $n Bits.
	 * @return array
	 */
	private static function rotl( $l, $n ) {
		$hi = $l[0];
		$lo = $l[1];
		if ( $n >= 32 ) {
			list( $hi, $lo ) = array( $lo, $hi );
			$n -= 32;
		}
		if ( 0 === $n ) {
			return array( $hi, $lo );
		}
		return array(
			( ( $hi << $n ) | ( $lo >> ( 32 - $n ) ) ) & 0xFFFFFFFF,
			( ( $lo << $n ) | ( $hi >> ( 32 - $n ) ) ) & 0xFFFFFFFF,
		);
	}

	/**
	 * Keccak-f[1600] permutation.
	 *
	 * @param array $a State: 25 lanes [hi, lo].
	 * @return array
	 */
	private static function permute( $a ) {
		for ( $round = 0; $round < 24; $round++ ) {
			$c = array();
			for ( $x = 0; $x < 5; $x++ ) {
				$c[ $x ] = array(
					$a[ $x ][0] ^ $a[ $x + 5 ][0] ^ $a[ $x + 10 ][0] ^ $a[ $x + 15 ][0] ^ $a[ $x + 20 ][0],
					$a[ $x ][1] ^ $a[ $x + 5 ][1] ^ $a[ $x + 10 ][1] ^ $a[ $x + 15 ][1] ^ $a[ $x + 20 ][1],
				);
			}
			for ( $x = 0; $x < 5; $x++ ) {
				$r = self::rotl( $c[ ( $x + 1 ) % 5 ], 1 );
				$d = array( $c[ ( $x + 4 ) % 5 ][0] ^ $r[0], $c[ ( $x + 4 ) % 5 ][1] ^ $r[1] );
				for ( $y = 0; $y < 25; $y += 5 ) {
					$a[ $x + $y ][0] ^= $d[0];
					$a[ $x + $y ][1] ^= $d[1];
				}
			}
			$b = array();
			for ( $x = 0; $x < 5; $x++ ) {
				for ( $y = 0; $y < 5; $y++ ) {
					$b[ $y + 5 * ( ( 2 * $x + 3 * $y ) % 5 ) ] = self::rotl( $a[ $x + 5 * $y ], self::$rot[ $x + 5 * $y ] );
				}
			}
			for ( $x = 0; $x < 5; $x++ ) {
				for ( $y = 0; $y < 25; $y += 5 ) {
					$n1          = $b[ ( ( $x + 1 ) % 5 ) + $y ];
					$n2          = $b[ ( ( $x + 2 ) % 5 ) + $y ];
					$a[ $x + $y ] = array(
						( $b[ $x + $y ][0] ^ ( ( ~$n1[0] ) & $n2[0] ) ) & 0xFFFFFFFF,
						( $b[ $x + $y ][1] ^ ( ( ~$n1[1] ) & $n2[1] ) ) & 0xFFFFFFFF,
					);
				}
			}
			$a[0][0] ^= self::$rc[ $round ][0];
			$a[0][1] ^= self::$rc[ $round ][1];
		}
		return $a;
	}
}
}

/**
 * Shares and order plans.
 */
if (!class_exists('BlokbayTicketsShares', false)) {
final class BlokbayTicketsShares {

	/**
	 * Maximum number of wallets in one payment (the organizer or main wallet plus 6 partners): limit of the public split contract.
	 */
	const MAX_RECIPIENTS = 7;

	/**
	 * Partners per event besides the organizer.
	 */
	const MAX_PARTNERS = 6;

	/**
	 * Blokbay fee on the net amount, in basis points: 101 / 10101 of the price paid = 1.00%.
	 */
	const FEE_BPS = 101;

	/**
	 * Placeholder for the main wallet of the store while it is not set (never sent to the API).
	 */
	const MAIN = 'main';

	/**
	 * Smallest part a partner can receive in one payment (about 1 USD), in minor units of each currency. Checked again by the API.
	 */
	const MIN_PART = array(
		'USD' => 100,
		'EUR' => 100,
		'GBP' => 100,
		'CHF' => 100,
		'JPY' => 200,
		'CAD' => 200,
		'AUD' => 200,
		'SGD' => 200,
		'HKD' => 1000,
		'AED' => 400,
	);

	/**
	 * Smallest order that can be split automatically (about 10 USD), in minor units. Checked again by the API.
	 */
	const MIN_TOTAL = array(
		'USD' => 1000,
		'EUR' => 1000,
		'GBP' => 1000,
		'CHF' => 1000,
		'JPY' => 1700,
		'CAD' => 1500,
		'AUD' => 1700,
		'SGD' => 1500,
		'HKD' => 8000,
		'AED' => 3700,
	);

	/**
	 * Percentage typed by a person ("30", "12.5", "7,25") in basis points (3000, 1250, 725), or 0 when not valid.
	 * Accepted: more than 0 and at most 100, with at most 2 decimals.
	 *
	 * @param mixed $value Percentage.
	 * @return int
	 */
	public static function bps( $value ) {
		$s = trim( str_replace( ',', '.', is_scalar( $value ) ? (string) $value : '' ) );
		if ( ! preg_match( '/^(\d{1,3})(?:\.(\d{1,2}))?$/', $s, $m ) ) {
			return 0;
		}
		$bps = (int) $m[1] * 100 + (int) str_pad( isset( $m[2] ) ? $m[2] : '', 2, '0' );
		return ( $bps > 0 && $bps <= 10000 ) ? $bps : 0;
	}

	/**
	 * Basis points as a percentage for display ("30", "12.5").
	 *
	 * @param int $bps Basis points.
	 * @return string
	 */
	public static function pct( $bps ) {
		return rtrim( rtrim( number_format( (int) $bps / 100, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Checks the shares typed for an event.
	 *
	 * Input: array( 'organizer_name' => string, 'organizer_wallet' => string, 'partners' => array of array( name, wallet, share ) ).
	 * Empty partner rows are ignored. The organizer receives what the partners leave (100% minus their shares); an empty organizer
	 * wallet means the main wallet of the store.
	 *
	 * @param array $raw Typed values (already unslashed and sanitized as text).
	 * @return array array( 'config' => array|null, 'errors' => array of array( 'row' => int, 'code' => string ) ). Row 0 = organizer.
	 */
	public static function normalize( array $raw ) {
		$errors   = array();
		$org_raw  = isset( $raw['organizer_wallet'] ) ? trim( (string) $raw['organizer_wallet'] ) : '';
		$org      = '' === $org_raw ? '' : BlokbayTicketsWallet::normalize( $org_raw );
		$partners = array();
		$seen     = array();
		$sum      = 0;
		if ( '' !== $org_raw && '' === $org ) {
			$errors[] = array(
				'row'  => 0,
				'code' => 'wallet_' . BlokbayTicketsWallet::problem( $org_raw ),
			);
		}
		if ( '' !== $org ) {
			$seen[ strtolower( $org ) ] = true;
		}
		$rows = isset( $raw['partners'] ) && is_array( $raw['partners'] ) ? array_values( $raw['partners'] ) : array();
		foreach ( $rows as $i => $p ) {
			$row    = $i + 1;
			$name   = self::clean_name( isset( $p['name'] ) ? $p['name'] : '' );
			$wraw   = isset( $p['wallet'] ) ? trim( (string) $p['wallet'] ) : '';
			$share  = isset( $p['share'] ) ? trim( (string) $p['share'] ) : '';
			if ( '' === $name && '' === $wraw && '' === $share ) {
				continue;
			}
			if ( count( $partners ) >= self::MAX_PARTNERS ) {
				$errors[] = array(
					'row'  => $row,
					'code' => 'too_many',
				);
				break;
			}
			$w = BlokbayTicketsWallet::normalize( $wraw );
			if ( '' === $w ) {
				$errors[] = array(
					'row'  => $row,
					'code' => 'wallet_' . BlokbayTicketsWallet::problem( $wraw ),
				);
				continue;
			}
			if ( isset( $seen[ strtolower( $w ) ] ) ) {
				$errors[] = array(
					'row'  => $row,
					'code' => 'duplicate',
				);
				continue;
			}
			$bps = self::bps( $share );
			if ( ! $bps || $bps >= 10000 ) {
				$errors[] = array(
					'row'  => $row,
					'code' => 'share',
				);
				continue;
			}
			$seen[ strtolower( $w ) ] = true;
			$sum                     += $bps;
			$partners[]               = array(
				'name'   => $name,
				'wallet' => $w,
				'bps'    => $bps,
			);
		}
		if ( $sum > 10000 ) {
			$errors[] = array(
				'row'  => 0,
				'code' => 'sum',
			);
		}
		if ( $errors ) {
			return array(
				'config' => null,
				'errors' => $errors,
			);
		}
		return array(
			'config' => array(
				'organizer_name'   => self::clean_name( isset( $raw['organizer_name'] ) ? $raw['organizer_name'] : '' ),
				'organizer_wallet' => $org,
				'partners'         => $partners,
			),
			'errors' => array(),
		);
	}

	/**
	 * Name of a recipient as plain text, at most 80 characters.
	 *
	 * @param mixed $value Name.
	 * @return string
	 */
	public static function clean_name( $value ) {
		$s = is_scalar( $value ) ? trim( preg_replace( '/[\x00-\x1F\x7F<>]/u', '', preg_replace( '/<[^>]*>/', '', (string) $value ) ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 80 ) : substr( $s, 0, 80 );
	}

	/**
	 * True when a saved configuration sends at least one part to a partner (otherwise everything goes to one wallet).
	 *
	 * @param mixed $config Saved configuration.
	 * @return bool
	 */
	public static function has_partners( $config ) {
		return is_array( $config ) && ! empty( $config['partners'] );
	}

	/**
	 * Recipients of an event as shares that add up to 10000 basis points: the organizer (or the main wallet) receives the rest.
	 *
	 * @param array  $config      Saved configuration (normalize()).
	 * @param string $main_wallet Main wallet of the store (EIP-55) or ''.
	 * @param string $main_name   Name shown for the main wallet.
	 * @return array List of array( 'wallet', 'name', 'bps', 'organizer' => bool ).
	 */
	public static function event_recipients( array $config, $main_wallet, $main_name = '' ) {
		$out  = array();
		$sum  = 0;
		$org  = isset( $config['organizer_wallet'] ) ? (string) $config['organizer_wallet'] : '';
		$name = isset( $config['organizer_name'] ) && '' !== $config['organizer_name'] ? (string) $config['organizer_name'] : (string) $main_name;
		foreach ( isset( $config['partners'] ) && is_array( $config['partners'] ) ? $config['partners'] : array() as $p ) {
			$sum  += (int) $p['bps'];
			$out[] = array(
				'wallet'    => (string) $p['wallet'],
				'name'      => (string) $p['name'],
				'bps'       => (int) $p['bps'],
				'organizer' => false,
			);
		}
		if ( $sum < 10000 ) {
			array_unshift(
				$out,
				array(
					'wallet'    => '' !== $org ? $org : (string) $main_wallet,
					'name'      => $name,
					'bps'       => 10000 - $sum,
					'organizer' => true,
				)
			);
		}
		return $out;
	}

	/**
	 * Splits an amount by shares with the largest remainder method: the parts add up exactly to the amount.
	 *
	 * @param int   $amount Amount in minor units (can be 0).
	 * @param int[] $bps    Shares in basis points (sum 10000).
	 * @return int[]
	 */
	public static function allocate( $amount, array $bps ) {
		$amount = (int) $amount;
		$parts  = array();
		$rem    = array();
		$given  = 0;
		foreach ( array_values( $bps ) as $i => $b ) {
			$exact      = $amount * (int) $b;
			$parts[ $i ] = intdiv( $exact, 10000 );
			$rem[ $i ]   = $exact - $parts[ $i ] * 10000;
			$given      += $parts[ $i ];
		}
		$left = $amount - $given;
		arsort( $rem );
		foreach ( array_keys( $rem ) as $i ) {
			if ( $left <= 0 ) {
				break;
			}
			++$parts[ $i ];
			--$left;
		}
		return $parts;
	}

	/**
	 * Blokbay fee of a payment: floor(total * 101 / 10101), 1.00% of the price paid (same formula as the service).
	 *
	 * @param int $total Total in minor units.
	 * @return int
	 */
	public static function fee( $total ) {
		return intdiv( (int) $total * self::FEE_BPS, 10000 + self::FEE_BPS );
	}

	/**
	 * Plan of an order.
	 *
	 * Input:
	 * - total:       order total in minor units;
	 * - currency:    ISO code;
	 * - main_wallet: main wallet of the store (EIP-55) or '';
	 * - main_name:   name shown for the main wallet;
	 * - lines:       list of array( 'event' => key, 'event_name' => string, 'ticket' => bool, 'qty' => int, 'gross' => minor units
	 *                of the line with tax, 'config' => saved configuration or null ). Everything that is not in a line (shipping, fees) goes to the main wallet.
	 *
	 * Each wallet receives its gross part minus the same 1% (the fee is shared in proportion). The wallet with the largest part is the
	 * principal and receives the rest, so rounding never makes a part negative.
	 *
	 * @param array $in Input.
	 * @return array array( 'mode' => 'single'|'split'|'manual', 'error' => string, 'recipients' => list, 'fee' => int, 'events' => map ).
	 *               single: everything for the main wallet (a normal payment, no split needed);
	 *               split:  the payment can be split automatically (recipients with 'rest' for the principal and 'net' for the others);
	 *               manual: the order has partners but cannot be split automatically (error says why), 'net' says what each one is owed.
	 */
	public static function plan( array $in ) {
		$total    = (int) $in['total'];
		$currency = strtoupper( (string) $in['currency'] );
		$main     = isset( $in['main_wallet'] ) ? (string) $in['main_wallet'] : '';
		$mname    = isset( $in['main_name'] ) ? (string) $in['main_name'] : '';
		$gross    = array(); // lowercase wallet => array( wallet, name, gross ).
		$events   = array();
		$any      = false;
		$sum      = 0;
		$add      = function ( $wallet, $name, $amount ) use ( &$gross ) {
			$k = strtolower( $wallet );
			if ( ! isset( $gross[ $k ] ) ) {
				$gross[ $k ] = array(
					'wallet' => $wallet,
					'name'   => $name,
					'gross'  => 0,
				);
			} elseif ( '' === $gross[ $k ]['name'] && '' !== $name ) {
				$gross[ $k ]['name'] = $name;
			}
			$gross[ $k ]['gross'] += $amount;
		};
		foreach ( isset( $in['lines'] ) && is_array( $in['lines'] ) ? $in['lines'] : array() as $l ) {
			$amount = max( 0, (int) $l['gross'] );
			$sum   += $amount;
			$cfg    = isset( $l['config'] ) && is_array( $l['config'] ) ? $l['config'] : array();
			$key    = (string) $l['event'];
			if ( ! isset( $events[ $key ] ) ) {
				$events[ $key ] = array(
					'name'  => (string) $l['event_name'],
					'qty'    => 0,
					'gross'  => 0,
					'ticket' => false,
					'parts'  => array(),
				);
			}
			$events[ $key ]['ticket'] = $events[ $key ]['ticket'] || ! empty( $l['ticket'] );
			$events[ $key ]['qty']   += max( 0, (int) $l['qty'] );
			$events[ $key ]['gross'] += $amount;
			$recipients               = self::event_recipients( $cfg, '' !== $main ? $main : self::MAIN, $mname );
			if ( self::has_partners( $cfg ) || ( isset( $cfg['organizer_wallet'] ) && '' !== $cfg['organizer_wallet'] && ! self::same( $cfg['organizer_wallet'], $main ) ) ) {
				$any = true;
			}
			foreach ( self::allocate( $amount, array_column( $recipients, 'bps' ) ) as $i => $part ) {
				$add( $recipients[ $i ]['wallet'], $recipients[ $i ]['name'], $part );
				$wk                                = strtolower( $recipients[ $i ]['wallet'] );
				$events[ $key ]['parts'][ $wk ]    = ( isset( $events[ $key ]['parts'][ $wk ] ) ? $events[ $key ]['parts'][ $wk ] : 0 ) + $part;
				$events[ $key ]['names'][ $wk ]    = $recipients[ $i ]['name'];
				$events[ $key ]['wallets'][ $wk ]  = $recipients[ $i ]['wallet'];
			}
		}
		if ( ! $any ) {
			return array(
				'mode'       => 'single',
				'error'      => '',
				'recipients' => array(),
				'fee'        => self::fee( $total ),
				'events'     => self::net_events( $events, $total ),
			);
		}
		$extra = $total - $sum; // Shipping, fees and rounding of the store: main wallet.
		if ( 0 !== $extra ) {
			$add( '' !== $main ? $main : self::MAIN, $mname, $extra );
		}
		if ( '' === $main && isset( $gross[ strtolower( self::MAIN ) ] ) && 0 !== $gross[ strtolower( self::MAIN ) ]['gross'] ) {
			// Part of the order belongs to the main wallet of the store, which is not set.
			return self::manual( 'main_wallet', $gross, $events, $total );
		}
		foreach ( $gross as $k => $g ) {
			if ( $g['gross'] < 0 ) {
				return self::manual( 'total', $gross, $events, $total );
			}
			if ( 0 === $g['gross'] ) {
				unset( $gross[ $k ] );
			}
		}
		if ( count( $gross ) < 2 ) {
			// One wallet only: if it is the main wallet this is a normal payment, otherwise the split needs a second wallet.
			$only = reset( $gross );
			if ( $only && self::same( $only['wallet'], $main ) ) {
				return array(
					'mode'       => 'single',
					'error'      => '',
					'recipients' => array(),
					'fee'        => self::fee( $total ),
					'events'     => self::net_events( $events, $total ),
				);
			}
			return self::manual( 'one_wallet', $gross, $events, $total );
		}
		if ( count( $gross ) > self::MAX_RECIPIENTS ) {
			return self::manual( 'too_many', $gross, $events, $total );
		}
		if ( $total < ( isset( self::MIN_TOTAL[ $currency ] ) ? self::MIN_TOTAL[ $currency ] : 1000 ) ) {
			return self::manual( 'amount', $gross, $events, $total );
		}
		$recipients = self::net( $gross, $total, $main );
		$min        = isset( self::MIN_PART[ $currency ] ) ? self::MIN_PART[ $currency ] : 100;
		foreach ( $recipients as $r ) {
			if ( $r['net'] < $min ) {
				return self::manual( 'min', $gross, $events, $total );
			}
		}
		return array(
			'mode'       => 'split',
			'error'      => '',
			'recipients' => $recipients,
			'fee'        => self::fee( $total ),
			'events'     => self::net_events( $events, $total ),
		);
	}

	/**
	 * Net parts: each wallet receives floor(gross * (total - fee) / total); the principal (largest gross part, the main wallet on a
	 * tie) receives the rest. The principal is listed first.
	 *
	 * @param array  $gross Wallets with gross parts.
	 * @param int    $total Total.
	 * @param string $main  Main wallet.
	 * @return array
	 */
	private static function net( array $gross, $total, $main ) {
		$fee   = self::fee( $total );
		$net   = $total - $fee;
		$pkey  = null;
		$pbest = -1;
		foreach ( $gross as $k => $g ) {
			if ( $g['gross'] > $pbest || ( $g['gross'] === $pbest && self::same( $g['wallet'], $main ) ) ) {
				$pkey  = $k;
				$pbest = $g['gross'];
			}
		}
		$out   = array();
		$given = 0;
		foreach ( $gross as $k => $g ) {
			if ( $k === $pkey ) {
				continue;
			}
			$part   = $total > 0 ? intdiv( $g['gross'] * $net, $total ) : 0;
			$given += $part;
			$out[]  = array(
				'wallet' => $g['wallet'],
				'name'   => $g['name'],
				'rest'   => false,
				'gross'  => $g['gross'],
				'net'    => $part,
			);
		}
		array_unshift(
			$out,
			array(
				'wallet' => $gross[ $pkey ]['wallet'],
				'name'   => $gross[ $pkey ]['name'],
				'rest'   => true,
				'gross'  => $gross[ $pkey ]['gross'],
				'net'    => $net - $given,
			)
		);
		return $out;
	}

	/**
	 * Plan that cannot be split automatically: what each wallet is owed, for an order note.
	 *
	 * @param string $error  Reason.
	 * @param array  $gross  Wallets with gross parts.
	 * @param array  $events Events.
	 * @param int    $total  Total.
	 * @return array
	 */
	private static function manual( $error, array $gross, array $events, $total ) {
		$fee = self::fee( $total );
		$out = array();
		foreach ( $gross as $g ) {
			if ( $g['gross'] > 0 ) {
				$out[] = array(
					'wallet' => $g['wallet'],
					'name'   => $g['name'],
					'rest'   => false,
					'gross'  => $g['gross'],
					'net'    => $total > 0 ? intdiv( $g['gross'] * ( $total - $fee ), $total ) : 0,
				);
			}
		}
		return array(
			'mode'       => 'manual',
			'error'      => $error,
			'recipients' => $out,
			'fee'        => $fee,
			'events'     => self::net_events( $events, $total ),
		);
	}

	/**
	 * Events with the net part of each wallet (gross part minus the shared 1%).
	 *
	 * @param array $events Events with gross parts.
	 * @param int   $total  Order total.
	 * @return array
	 */
	private static function net_events( array $events, $total ) {
		$ratio_num = $total - self::fee( $total );
		foreach ( $events as $k => $e ) {
			$parts = array();
			foreach ( $e['parts'] as $wk => $g ) {
				$parts[] = array(
					'wallet' => isset( $e['wallets'][ $wk ] ) ? $e['wallets'][ $wk ] : $wk,
					'name'   => isset( $e['names'][ $wk ] ) ? $e['names'][ $wk ] : '',
					'gross'  => $g,
					'net'    => $total > 0 ? intdiv( $g * $ratio_num, $total ) : 0,
				);
			}
			$events[ $k ] = array(
				'name'   => $e['name'],
				'qty'    => $e['qty'],
				'gross'  => $e['gross'],
				'ticket' => $e['ticket'],
				'parts'  => $parts,
			);
		}
		return $events;
	}

	/**
	 * Same wallet, whatever the letter case.
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		return '' !== (string) $a && strtolower( (string) $a ) === strtolower( (string) $b );
	}

	/**
	 * Minor units as a decimal string ("1250" with 2 decimals = "12.50").
	 *
	 * @param int $minor    Amount in minor units.
	 * @param int $decimals Decimals.
	 * @return string
	 */
	public static function minor_str( $minor, $decimals ) {
		$minor = (int) $minor;
		if ( 0 === (int) $decimals ) {
			return (string) $minor;
		}
		$neg = $minor < 0;
		$s   = str_pad( (string) abs( $minor ), $decimals + 1, '0', STR_PAD_LEFT );
		return ( $neg ? '-' : '' ) . substr( $s, 0, -$decimals ) . '.' . substr( $s, -$decimals );
	}

	/**
	 * Decimal amount in minor units (rounded to the decimals of the currency).
	 *
	 * @param float|string $value    Amount.
	 * @param int          $decimals Decimals.
	 * @return int
	 */
	public static function to_minor( $value, $decimals ) {
		return (int) round( (float) $value * pow( 10, (int) $decimals ) );
	}
}
}
