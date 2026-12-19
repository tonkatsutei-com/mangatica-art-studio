<?php
/**
 * Art Studio のページ画像出力（EXT-A05）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\Episode\EpisodeRepository;
use Mangatica\Storage\PrivateStorage;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 合成済みのページ画像を、1 ページずつまたは ZIP で出力する（EXT-A05 の画像出力）。
 *
 * - 出力は「既存データの読み出し」であり、画像生成・AI 呼び出し・課金を伴わない。
 * - 契約（ライセンス）の有効性では止めない（資産保持: 契約終了後も自分のデータは出力できる）。
 * - 非公開ストレージの読み出しは `PrivateStorage::pathForKey()` が許可したキーのみを使う。
 */
final class PageExporter {

	/**
	 * ZIP に同梱するページの最大件数。
	 */
	public const MAX_PAGES = 100;

	/**
	 * 1 ページの最大バイト数（10MB）。
	 */
	public const MAX_PAGE_BYTES = 10485760;

	/**
	 * 出力できるページの一覧（UI と ZIP の目次で使う）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array[] page_no / asset_id / mime / ext / file / storage_key / width / height / render_mode / bytes
	 */
	public static function pages( int $episodeId ): array {
		if ( $episodeId <= 0 ) {
			return array();
		}
		$state = RenderState::get( $episodeId );
		$pages = isset( $state['pages'] ) && is_array( $state['pages'] ) ? $state['pages'] : array();
		$list  = array();
		foreach ( $pages as $key => $page ) {
			if ( ! is_array( $page ) || empty( $page['asset_id'] ) || empty( $page['storage_key'] ) ) {
				continue;
			}
			$pageNo = (int) ( $page['page_no'] ?? $key );
			if ( $pageNo <= 0 ) {
				continue;
			}
			$mime            = self::mime( (string) ( $page['mime'] ?? 'image/png' ) );
			$list[ $pageNo ] = array(
				'page_no'     => $pageNo,
				'asset_id'    => (int) $page['asset_id'],
				'mime'        => $mime,
				'ext'         => self::extension( $mime ),
				'file'        => self::fileName( $episodeId, $pageNo, $mime ),
				'storage_key' => (string) $page['storage_key'],
				'width'       => (int) ( $page['width'] ?? 0 ),
				'height'      => (int) ( $page['height'] ?? 0 ),
				'render_mode' => (string) ( $page['render_mode'] ?? '' ),
				'bytes'       => (int) ( $page['bytes'] ?? 0 ),
			);
		}
		ksort( $list );
		return array_values( $list );
	}

	/**
	 * 1 ページ分の画像バイト列を読み出す（個別ダウンロード用）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @param int $pageNo    ページ番号。
	 * @return array|\WP_Error bytes / mime / filename
	 */
	public static function readPage( int $episodeId, int $pageNo ) {
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		foreach ( self::pages( $episodeId ) as $page ) {
			if ( $page['page_no'] !== $pageNo ) {
				continue;
			}
			$bytes = self::readBytes( $page );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}
			return array(
				'bytes'    => $bytes,
				'mime'     => $page['mime'],
				'filename' => $page['file'],
			);
		}
		return new \WP_Error( 'page_not_found', 'ページ画像が見つかりません。' );
	}

	/**
	 * 合成済みのページ画像を 1 つの ZIP にまとめる（呼び出し側が削除する）。
	 *
	 * 構成: `episode-<ID>-page-<NN>.<拡張子>`（ページ番号順）と `manifest.json`。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array|\WP_Error path / filename / mime / pages / skipped
	 */
	public static function createArchive( int $episodeId ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'zip_unavailable', 'この環境では ZIP を作成できません（ZipArchive 拡張が必要です）。' );
		}
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		$pages = self::pages( $episodeId );
		if ( empty( $pages ) ) {
			return new \WP_Error( 'no_pages', '出力できるページ画像がありません。先に作画とページ合成を実行してください。' );
		}

		// wp_tempnam() は管理画面のファイル API に含まれるため、CLI・REST からも使えるよう明示的に読み込む。
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$temporary = wp_tempnam( 'mangatica-art-studio-export-' . $episodeId );
		if ( false === $temporary || '' === $temporary ) {
			return new \WP_Error( 'temp_failed', '一時ファイルを作成できませんでした。' );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $temporary, \ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $temporary );
			return new \WP_Error( 'archive_failed', 'ZIP を作成できませんでした。' );
		}

		$included = array();
		$skipped  = 0;
		foreach ( $pages as $page ) {
			if ( count( $included ) >= self::MAX_PAGES ) {
				++$skipped;
				continue;
			}
			$bytes = self::readBytes( $page );
			if ( is_wp_error( $bytes ) ) {
				++$skipped;
				continue;
			}
			$zip->addFromString( $page['file'], $bytes );
			$included[] = array(
				'page_no'     => $page['page_no'],
				'file'        => $page['file'],
				'asset_id'    => $page['asset_id'],
				'mime'        => $page['mime'],
				'width'       => $page['width'],
				'height'      => $page['height'],
				'render_mode' => $page['render_mode'],
			);
		}
		if ( empty( $included ) ) {
			$zip->close();
			wp_delete_file( $temporary );
			return new \WP_Error( 'no_pages', '出力できるページ画像がありません。先に作画とページ合成を実行してください。' );
		}

		$state    = RenderState::get( $episodeId );
		$work     = WorkRepository::get( (int) $episode['work_id'] );
		$manifest = array(
			'schema_version'    => 1,
			'app'               => 'Mangatica-art-studio',
			'extension_version' => defined( 'MANGATICA_ART_STUDIO_VERSION' ) ? MANGATICA_ART_STUDIO_VERSION : '',
			'exported_at'       => gmdate( 'Y-m-d H:i:s' ),
			'episode_id'        => $episodeId,
			'episode_number'    => (int) ( $episode['episode_number'] ?? 0 ),
			'title'             => (string) ( $episode['title'] ?? '' ),
			'work_id'           => (int) ( $work['id'] ?? 0 ),
			'work_name'         => (string) ( $work['name'] ?? '' ),
			'layout'            => (string) ( $state['layout'] ?? '' ),
			'mode'              => (string) ( $state['mode'] ?? '' ),
			'pages'             => $included,
			'skipped'           => $skipped,
		);
		$zip->addFromString( 'manifest.json', self::json( $manifest ) );
		$zip->close();

		return array(
			'path'     => $temporary,
			'filename' => sprintf( 'mangatica-art-studio-episode-%d-%s.zip', $episodeId, gmdate( 'Ymd-His' ) ),
			'mime'     => 'application/zip',
			'pages'    => count( $included ),
			'skipped'  => $skipped,
		);
	}

	/**
	 * ページ画像のバイト列を非公開ストレージから読み出す。
	 *
	 * @param array $page PageExporter::pages() の 1 件。
	 * @return string|\WP_Error
	 */
	private static function readBytes( array $page ) {
		$path = PrivateStorage::pathForKey( (string) ( $page['storage_key'] ?? '' ) );
		if ( null === $path || ! is_readable( $path ) ) {
			return new \WP_Error( 'page_missing', 'ページ画像のファイルが見つかりません。' );
		}
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $size <= 0 || $size > self::MAX_PAGE_BYTES ) {
			return new \WP_Error( 'page_too_large', 'ページ画像のサイズが範囲外です。' );
		}
		$bytes = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bytes ) {
			return new \WP_Error( 'page_unreadable', 'ページ画像を読み取れませんでした。' );
		}
		return $bytes;
	}

	/**
	 * MIME を対応形式（png / jpeg / webp）へ正規化する。
	 *
	 * @param string $mime 入力の MIME。
	 * @return string
	 */
	private static function mime( string $mime ): string {
		$mime = strtolower( trim( $mime ) );
		if ( in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp' ), true ) ) {
			return $mime;
		}
		return 'image/png';
	}

	/**
	 * MIME に対応する拡張子を返す。
	 *
	 * @param string $mime 正規化済み MIME。
	 * @return string
	 */
	private static function extension( string $mime ): string {
		switch ( $mime ) {
			case 'image/jpeg':
				return 'jpg';
			case 'image/webp':
				return 'webp';
			default:
				return 'png';
		}
	}

	/**
	 * 出力ファイル名を組み立てる（ページ番号は 2 桁で 0 埋め）。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param int    $pageNo    ページ番号。
	 * @param string $mime      正規化済み MIME。
	 * @return string
	 */
	private static function fileName( int $episodeId, int $pageNo, string $mime ): string {
		return sprintf( 'episode-%d-page-%02d.%s', $episodeId, $pageNo, self::extension( $mime ) );
	}

	/**
	 * JSON 文字列を作る。
	 *
	 * @param mixed $data データ。
	 * @return string
	 */
	private static function json( $data ): string {
		$encoded = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) ? $encoded . "\n" : "null\n";
	}
}
