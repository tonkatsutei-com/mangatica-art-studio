<?php
/**
 * 人物の基準画像（参照画像）の収集と AI 画像生成への受け渡し（image.reference）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\Storage\PrivateStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Character Sheet の基準画像（character_reference 素材）を、作画するコマ・ページ・表紙の
 * 登場人物に絞って集め、Core の Gateway（WordPress AI Client）へ渡す File の一覧にする。
 *
 * - 参照画像は Character Sheet の references（character_id で人物へ紐付いた character_reference 素材）から取る。
 * - ファイルは非公開ストレージのキーから読み、画像（JPEG / PNG / WebP）として読めるものだけを採用する。
 * - 既定は有効（最大 2 枚・Core の ArtworkService::references() と同じ上限）。
 *   フィルタ `mangatica_art_studio_reference_images_enabled`（bool）で無効化でき、
 *   `mangatica_art_studio_reference_images_limit`（1〜4）で上限を変えられる。
 * - 参照画像に対応しないプロバイダでは、ファイルは生成結果に影響しない（プロバイダ側の扱いに従う）。
 */
final class ReferenceImages {

	/**
	 * 参照画像の有効・無効を切り替えるフィルタ名。
	 */
	public const FILTER_ENABLED = 'mangatica_art_studio_reference_images_enabled';

	/**
	 * 参照画像の上限枚数を変えるフィルタ名。
	 */
	public const FILTER_LIMIT = 'mangatica_art_studio_reference_images_limit';

	/**
	 * 既定の最大枚数（Core の ArtworkService::references() と同じ）。
	 */
	public const MAX_FILES = 2;

	/**
	 * 上限枚数の最大値（過剰な送信を防ぐ）。
	 */
	public const MAX_FILES_LIMIT = 4;

	/**
	 * 採用する画像の MIME 種別。
	 */
	private const ALLOWED_MIME = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * 参照画像が有効か（フィルタで無効化できる）。
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( self::FILTER_ENABLED, true );
	}

	/**
	 * 採用する参照画像の最大枚数（1〜4 に丸める）。
	 *
	 * @return int
	 */
	public static function limit(): int {
		$limit = (int) apply_filters( self::FILTER_LIMIT, self::MAX_FILES );
		return max( 1, min( self::MAX_FILES_LIMIT, $limit ) );
	}

	/**
	 * ページ（コマ番号の一覧）に登場する人物名を、ネームの順に重複なく返す。
	 *
	 * @param array $panels       正規化済みのコマ（コマ番号キー）。
	 * @param int[] $panelNumbers 対象のコマ番号（空なら全コマ）。
	 * @return string[]
	 */
	public static function namesInPanels( array $panels, array $panelNumbers = array() ): array {
		$targets = empty( $panelNumbers ) ? array_keys( $panels ) : array_map( 'intval', $panelNumbers );
		$names   = array();
		foreach ( $targets as $no ) {
			$panel = null;
			if ( isset( $panels[ $no ] ) && is_array( $panels[ $no ] ) ) {
				$panel = $panels[ $no ];
			} elseif ( isset( $panels[ (string) $no ] ) && is_array( $panels[ (string) $no ] ) ) {
				$panel = $panels[ (string) $no ];
			}
			if ( ! is_array( $panel ) ) {
				continue;
			}
			$characters = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			foreach ( $characters as $name ) {
				$name = trim( (string) $name );
				if ( '' !== $name ) {
					$names[ $name ] = $name;
				}
			}
		}
		return array_values( $names );
	}

	/**
	 * 人物名に対応する参照画像を集める（人物ごとに 1 枚・合計は上限まで）。
	 *
	 * @param array    $sheets CharacterSheet::getForWork() の結果（名前キー）。
	 * @param string[] $names  登場人物名。
	 * @return array[] path / mime / character / asset_id。
	 */
	public static function resolve( array $sheets, array $names ): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$limit   = self::limit();
		$out     = array();
		$seenKey = array();
		foreach ( $names as $name ) {
			$name  = trim( (string) $name );
			$sheet = '' !== $name && isset( $sheets[ $name ] ) && is_array( $sheets[ $name ] ) ? $sheets[ $name ] : null;
			if ( null === $sheet ) {
				continue;
			}
			$references = isset( $sheet['references'] ) && is_array( $sheet['references'] ) ? $sheet['references'] : array();
			foreach ( $references as $reference ) {
				if ( ! is_array( $reference ) ) {
					continue;
				}
				$key = isset( $reference['storage_key'] ) ? (string) $reference['storage_key'] : '';
				if ( '' === $key || isset( $seenKey[ $key ] ) ) {
					continue;
				}
				$resolved = self::resolveFile( $key );
				if ( null === $resolved ) {
					continue;
				}
				$seenKey[ $key ] = true;
				$out[]           = array(
					'path'      => $resolved['path'],
					'mime'      => $resolved['mime'],
					'character' => $name,
					'asset_id'  => isset( $reference['id'] ) ? (int) $reference['id'] : 0,
				);
				break; // 人物ごとに 1 枚（最初に読めた基準画像を採用する）。
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 参照画像を AI Client の File DTO の一覧へ変換する（非対応環境では空）。
	 *
	 * @param array[] $references resolve() の結果。
	 * @return array File の一覧（\WordPress\AiClient\Files\DTO\File）。
	 */
	public static function files( array $references ): array {
		if ( ! class_exists( '\WordPress\AiClient\Files\DTO\File' ) ) {
			return array();
		}
		$files = array();
		foreach ( $references as $reference ) {
			try {
				$files[] = \WordPress\AiClient\Files\DTO\File::fromLocalPath( (string) $reference['path'], (string) $reference['mime'] );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return $files;
	}

	/**
	 * Gateway のオプションへ参照画像（`files`）を追加する。
	 *
	 * @param array    $gatewayOptions Gateway のオプション。
	 * @param array    $sheets         Character Sheet（名前キー）。
	 * @param string[] $names          登場人物名。
	 * @return array 参照画像を追加した Gateway のオプション（該当なしなら元のまま）。
	 */
	public static function attach( array $gatewayOptions, array $sheets, array $names ): array {
		$references = self::resolve( $sheets, $names );
		if ( empty( $references ) ) {
			return $gatewayOptions;
		}
		$files = self::files( $references );
		if ( empty( $files ) ) {
			return $gatewayOptions;
		}
		$existing                = isset( $gatewayOptions['files'] ) && is_array( $gatewayOptions['files'] ) ? $gatewayOptions['files'] : array();
		$gatewayOptions['files'] = array_merge( $existing, $files );
		return $gatewayOptions;
	}

	/**
	 * 非公開ストレージのキーから参照画像のローカルパスと MIME を取り出す。
	 *
	 * @param string $key 非公開ストレージのキー。
	 * @return array{path:string,mime:string}|null 読めない・画像でない場合は null。
	 */
	private static function resolveFile( string $key ): ?array {
		$path = PrivateStorage::pathForKey( $key );
		if ( null === $path || ! is_readable( $path ) ) {
			return null;
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 画像以外は false で判定する。
		if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
			return null;
		}
		$mime = (string) $info['mime'];
		if ( ! in_array( $mime, self::ALLOWED_MIME, true ) ) {
			return null;
		}
		return array(
			'path' => $path,
			'mime' => $mime,
		);
	}
}
