<?php
/**
 * Character Sheet（三面図・表情・衣装）の管理（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Character;

use Mangatica\Asset\AssetRepository;
use Mangatica\Character\CharacterRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 人物資料（Character Sheet）を Core の characters に `extension_data.artstudio` として保持する（EXT-A04）。
 *
 * Core の基本プロフィール（名前・役割・外見・性格・口調）に加え、
 * 三面図（turnaround）・表情（expressions）・衣装（costumes）・禁止事項（forbidden）・
 * 基準画像（Asset Library の character_reference 参照）を扱う。
 *
 * 既存の extension_data の未知キーは保持し、`artstudio` キーだけを読み書きする。
 */
final class CharacterSheet {

	/**
	 * extension_data 内の名前空間キー。
	 */
	public const EXTENSION_KEY = 'artstudio';

	/**
	 * 文字列配列の最大要素数と文字数。
	 */
	private const MAX_ITEMS  = 12;
	private const MAX_LENGTH = 160;

	/**
	 * 人物行と基準画像の参照から Character Sheet を正規化する。
	 *
	 * @param array $character 人物行。
	 * @param array $references 基準画像の参照（id / name / storage_key）。
	 * @return array
	 */
	public static function normalize( array $character, array $references = array() ): array {
		$extension = CharacterRepository::decodeField( $character, 'extension_data' );
		$art       = isset( $extension[ self::EXTENSION_KEY ] ) && is_array( $extension[ self::EXTENSION_KEY ] ) ? $extension[ self::EXTENSION_KEY ] : array();

		$refs = array();
		foreach ( $references as $reference ) {
			if ( ! is_array( $reference ) ) {
				continue;
			}
			$refs[] = array(
				'id'          => isset( $reference['id'] ) ? (int) $reference['id'] : 0,
				'name'        => isset( $reference['name'] ) ? sanitize_text_field( (string) $reference['name'] ) : '',
				'storage_key' => isset( $reference['storage_key'] ) ? (string) $reference['storage_key'] : '',
			);
		}

		return array(
			'id'           => isset( $character['id'] ) ? (int) $character['id'] : 0,
			'name'         => isset( $character['name'] ) ? (string) $character['name'] : '',
			'role'         => isset( $character['role'] ) ? (string) $character['role'] : '',
			'appearance'   => CharacterRepository::appearanceText( $character ),
			'personality'  => self::textValue( isset( $character['personality'] ) ? (string) $character['personality'] : '' ),
			'speech_style' => isset( $character['speech_style'] ) ? (string) $character['speech_style'] : '',
			'expressions'  => self::stringList( $art['expressions'] ?? array() ),
			'costumes'     => self::stringList( $art['costumes'] ?? array() ),
			'turnaround'   => self::stringList( $art['turnaround'] ?? array() ),
			'forbidden'    => self::stringList( $art['forbidden'] ?? array() ),
			'notes'        => isset( $art['notes'] ) ? self::clip( sanitize_textarea_field( (string) $art['notes'] ) ) : '',
			'references'   => $refs,
		);
	}

	/**
	 * 作品の全人物の Character Sheet を名前キーで返す。
	 *
	 * @param int $workId 作品 ID。
	 * @return array<string, array>
	 */
	public static function getForWork( int $workId ): array {
		$characters = CharacterRepository::listByWork( $workId );
		$refsByChar = self::referencesByCharacter( $workId );
		$sheets     = array();
		foreach ( $characters as $character ) {
			$characterId = (int) ( $character['id'] ?? 0 );
			$sheet       = self::normalize( $character, $refsByChar[ $characterId ] ?? array() );
			$key         = '' !== $sheet['name'] ? $sheet['name'] : '#' . $characterId;
			$sheets[ $key ] = $sheet;
		}
		return $sheets;
	}

	/**
	 * Character Sheet をプロンプト用の1行へ整形する。
	 *
	 * @param array $sheet 正規化済みシート。
	 * @return string
	 */
	public static function describe( array $sheet ): string {
		$name = isset( $sheet['name'] ) ? (string) $sheet['name'] : '';
		if ( '' === $name ) {
			return '';
		}
		$parts = array();
		$role  = isset( $sheet['role'] ) ? (string) $sheet['role'] : '';
		$head  = $name . ( '' !== $role ? '（' . $role . '）' : '' );
		$look  = isset( $sheet['appearance'] ) ? (string) $sheet['appearance'] : '';
		$parts[] = '' !== $look ? $head . ': ' . $look : $head;

		$labels = array(
			'costumes'    => '衣装',
			'expressions' => '表情',
			'turnaround'  => '三面図・設定',
			'forbidden'   => '禁止事項',
		);
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $sheet[ $key ] ) && is_array( $sheet[ $key ] ) ) {
				$parts[] = $label . ': ' . implode( '、', array_slice( $sheet[ $key ], 0, 4 ) );
			}
		}
		$text = implode( ' / ', $parts );
		return mb_substr( $text, 0, 400 );
	}

	/**
	 * Character Sheet の項目を更新する（extension_data.artstudio へ保存する）。
	 *
	 * 指定したキーだけを上書きし、未指定のキーと他の拡張のデータは保持する。
	 *
	 * @param int   $characterId 人物 ID。
	 * @param array $input       expressions / costumes / turnaround / forbidden / notes。
	 * @return array|\WP_Error 更新後のシート。
	 */
	public static function update( int $characterId, array $input ) {
		$character = CharacterRepository::get( $characterId );
		if ( ! $character ) {
			return new \WP_Error( 'character_not_found', '人物が見つかりません。' );
		}
		$extension = CharacterRepository::decodeField( $character, 'extension_data' );
		$current   = isset( $extension[ self::EXTENSION_KEY ] ) && is_array( $extension[ self::EXTENSION_KEY ] ) ? $extension[ self::EXTENSION_KEY ] : array();

		foreach ( array( 'expressions', 'costumes', 'turnaround', 'forbidden' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = self::stringList( $input[ $key ] );
			}
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$current['notes'] = self::clip( sanitize_textarea_field( (string) $input['notes'] ) );
		}
		$extension[ self::EXTENSION_KEY ] = $current;
		if ( ! CharacterRepository::update( $characterId, array( 'extension_data' => $extension ) ) ) {
			return new \WP_Error( 'character_save_failed', '人物資料を保存できませんでした。' );
		}
		$refs = self::referencesByCharacter( (int) ( $character['work_id'] ?? 0 ) );
		$fresh = CharacterRepository::get( $characterId );
		return $fresh ? self::normalize( $fresh, $refs[ $characterId ] ?? array() ) : array();
	}

	/**
	 * 人物ごとの基準画像参照を返す。
	 *
	 * @param int $workId 作品 ID。
	 * @return array<int, array[]>
	 */
	private static function referencesByCharacter( int $workId ): array {
		$map = array();
		if ( $workId <= 0 ) {
			return $map;
		}
		foreach ( AssetRepository::listByWork( $workId, 'character_reference' ) as $asset ) {
			$metadata    = AssetRepository::metadata( $asset );
			$characterId = isset( $metadata['character_id'] ) ? (int) $metadata['character_id'] : 0;
			if ( $characterId <= 0 ) {
				continue;
			}
			$map[ $characterId ][] = array(
				'id'          => (int) ( $asset['id'] ?? 0 ),
				'name'        => (string) ( $asset['name'] ?? '' ),
				'storage_key' => (string) ( $asset['private_storage_key'] ?? '' ),
			);
		}
		return $map;
	}

	/**
	 * 文字列または配列を、長さ制限付きの文字列配列へ正規化する。
	 *
	 * @param mixed $value 入力。
	 * @return string[]
	 */
	private static function stringList( $value ): array {
		if ( is_string( $value ) ) {
			$parts = preg_split( '/[\r\n,、]+/u', $value );
			$value = is_array( $parts ) ? $parts : array();
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$list = array();
		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				$item = implode( ' ', array_map( 'strval', $item ) );
			}
			$text = self::clip( sanitize_text_field( (string) $item ) );
			if ( '' !== $text ) {
				$list[] = $text;
			}
			if ( count( $list ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * JSON の性格欄から説明文を取り出す。
	 *
	 * @param string $json personality 列の JSON。
	 * @return string
	 */
	private static function textValue( string $json ): string {
		if ( '' === $json ) {
			return '';
		}
		$decoded = json_decode( $json, true );
		if ( is_string( $decoded ) ) {
			return $decoded;
		}
		if ( is_array( $decoded ) && isset( $decoded['description'] ) ) {
			return (string) $decoded['description'];
		}
		return '';
	}

	/**
	 * 文字列を最大長で切り詰める。
	 *
	 * @param string $text 文字列。
	 * @return string
	 */
	private static function clip( string $text ): string {
		return trim( mb_substr( trim( $text ), 0, self::MAX_LENGTH ) );
	}
}
