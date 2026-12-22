<?php
/**
 * 文字合成で使うセリフ文字列の整形（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Lettering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * セリフの前処理（括弧の除去・省略記号の統一・切り詰め）を扱う。
 */
final class Text {

	/**
	 * 縦書きの省略記号を「…」に統一する（「...」「・・・」→「…」）。
	 *
	 * @param string $text 文字列。
	 * @return string
	 */
	public static function normalizeEllipsis( string $text ): string {
		$text = (string) preg_replace( '/\.{2,}/u', '…', $text );
		$text = (string) preg_replace( '/[・･]{2,}/u', '…', $text );
		return $text;
	}

	/**
	 * 吹き出しに描くセリフの本文を返す。
	 *
	 * 括弧を抽出する場合（`$extractBrackets = true`）は「」の中身だけを使い、
	 * 「」と話者名は含めない。「」が無い地の文はそのまま使う。
	 * 改行は空白へ、前後の空白を除き、省略記号を「…」へ統一し、最大文字数で切る。
	 *
	 * @param string $text            ネームのセリフ。
	 * @param bool   $extractBrackets 「」の中身だけにするか。
	 * @param int    $maxLength       最大文字数。
	 * @return string
	 */
	public static function dialogue( string $text, bool $extractBrackets = true, int $maxLength = 120 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $text ) {
			return '';
		}
		if ( $extractBrackets && preg_match_all( '/「([^「」]*)」/u', $text, $matches ) && ! empty( $matches[1] ) ) {
			$parts = array();
			foreach ( $matches[1] as $inner ) {
				$inner = trim( (string) preg_replace( '/\s+/u', ' ', (string) $inner ) );
				if ( '' !== $inner ) {
					$parts[] = $inner;
				}
			}
			$text = implode( ' ', $parts );
			if ( '' === $text ) {
				return '';
			}
		}
		$text = self::normalizeEllipsis( $text );
		return mb_substr( $text, 0, max( 1, $maxLength ), 'UTF-8' );
	}
}
