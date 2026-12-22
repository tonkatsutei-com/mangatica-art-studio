<?php
/**
 * 作画プロンプトの共通部品（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Prompt;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 作画プロンプトの共通ブロック（画風・世界観・独自性・登場人物の表記）を組み立てる。
 *
 * コマ単位（Core の基本作画）でもページ／コマ単位（Art Studio）でも同じ表記を使う。
 * 各プラグイン固有の指示（レイアウト・吹き出しの位置など）は呼び出し側で追加する。
 */
final class ArtPrompt {

	/**
	 * 画風の既定値。
	 */
	public const DEFAULT_ART_STYLE = 'モノクロの日本マンガ、白黒線画、スクリーントーン';

	/**
	 * 既存の著作物を複製しないための共通ルール。
	 *
	 * @return string
	 */
	public static function originalityRule(): string {
		return '既存の第三者の著作物を複製せず、オリジナルの表現にしてください。';
	}

	/**
	 * スナップショットの画風（未設定なら既定）を返す。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @return string
	 */
	public static function artStyle( array $snapshot ): string {
		$style = isset( $snapshot['style_bible'] ) && is_array( $snapshot['style_bible'] ) ? $snapshot['style_bible'] : array();
		$art   = isset( $style['art_style'] ) ? trim( (string) $style['art_style'] ) : '';
		return '' !== $art ? $art : self::DEFAULT_ART_STYLE;
	}

	/**
	 * スナップショットの世界観（未設定なら空文字）を返す。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @return string
	 */
	public static function setting( array $snapshot ): string {
		$story   = isset( $snapshot['story_bible'] ) && is_array( $snapshot['story_bible'] ) ? $snapshot['story_bible'] : array();
		$setting = isset( $story['setting'] ) ? (string) $story['setting'] : '';
		return '' !== $setting ? mb_substr( $setting, 0, 400 ) : '';
	}

	/**
	 * 画風・世界観の行（「画風: …」「世界観: …」）を返す。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @return string[]
	 */
	public static function styleLines( array $snapshot ): array {
		$lines = array( '画風: ' . self::artStyle( $snapshot ) );
		$world = self::setting( $snapshot );
		if ( '' !== $world ) {
			$lines[] = '世界観: ' . $world;
		}
		return $lines;
	}

	/**
	 * コマの登場人物名を「、」区切りの文字列で返す（未設定なら空文字）。
	 *
	 * @param array $panel ネームのコマ。
	 * @return string
	 */
	public static function panelCharacters( array $panel ): string {
		if ( ! isset( $panel['characters'] ) || ! is_array( $panel['characters'] ) ) {
			return '';
		}
		$names = array();
		foreach ( $panel['characters'] as $name ) {
			$name = trim( (string) $name );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return implode( '、', $names );
	}

	/**
	 * コマの構図と登場人物を 1 行にまとめる（「構図（登場: 名前）」）。
	 *
	 * @param array $panel ネームのコマ。
	 * @return string
	 */
	public static function panelLine( array $panel ): string {
		$composition = isset( $panel['composition'] ) ? trim( (string) $panel['composition'] ) : '';
		$characters  = self::panelCharacters( $panel );
		if ( '' === $composition && '' === $characters ) {
			return '';
		}
		return $composition . ( '' !== $characters ? '（登場: ' . $characters . '）' : '' );
	}
}
