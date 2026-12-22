<?php
/**
 * Art Studio のライセンス設定画面。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Admin;

use Mangatica\ArtStudio\Asset\AssetLibrary;
use Mangatica\ArtStudio\Character\CharacterSheet;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\ArtStudio\License\Status;
use Mangatica\ArtStudio\Production\Evaluation;
use Mangatica\ArtStudio\Production\PageExporter;
use Mangatica\ArtStudio\Production\Lettering;
use Mangatica\ArtStudio\Production\Pipeline;
use Mangatica\ArtStudio\Production\PostPublisher;
use Mangatica\ArtStudio\Production\RenderState;
use Mangatica\ArtStudio\Production\VisualEditor;
use Mangatica\ArtStudio\System\Settings;
use Mangatica\Character\CharacterRepository;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Art Studio のライセンス設定画面（1 画面）。
 *
 * HTML は resources/templates/admin-license.php へ分離し、
 * 実行コードは値の準備・エスケープ・保存・検証だけを行う（PLAN §08 UI・§14）。
 */
final class AdminPage {

	/**
	 * 画面 slug。
	 */
	public const PAGE_SLUG = 'mangatica-art-studio';

	/**
	 * 作画の実行のエピソード一覧の 1 ページあたりの件数。
	 */
	public const EPISODES_PER_PAGE = 10;

	/**
	 * エピソード一覧のページ番号を表すクエリ引数（GET）。
	 */
	public const QUERY_EPISODES_PAGE = 'mangatica_episodes_page';

	/**
	 * 表示するタブを表すクエリ引数（GET）。
	 */
	public const QUERY_TAB = 'mangatica_tab';

	/**
	 * ライセンス保存の admin-post アクション。
	 */
	public const ACTION_SAVE = 'mangatica_art_studio_save_license';

	/**
	 * 再検証の admin-post アクション。
	 */
	public const ACTION_REFRESH = 'mangatica_art_studio_refresh_license';

	/**
	 * 作画ジョブ登録の admin-post アクション。
	 */
	public const ACTION_RENDER = 'mangatica_art_studio_render';

	/**
	 * ページ画像出力の admin-post アクション。
	 */
	public const ACTION_EXPORT = 'mangatica_art_studio_export';

	/**
	 * Character Sheet 保存の admin-post アクション。
	 */
	public const ACTION_SHEET = 'mangatica_art_studio_character_sheet';

	/**
	 * 視覚的編集（コマ位置・吹き出し位置）の保存の admin-post アクション。
	 */
	public const ACTION_LAYOUT = 'mangatica_art_studio_layout';

	/**
	 * 視覚的編集の上書きを既定へ戻す admin-post アクション。
	 */
	public const ACTION_LAYOUT_RESET = 'mangatica_art_studio_layout_reset';

	/**
	 * 編集用のページ画像プレビューを配信する admin-post アクション（GET）。
	 */
	public const ACTION_PREVIEW = 'mangatica_art_studio_preview';

	/**
	 * Asset Library（既存素材の基準画像への再利用）の admin-post アクション。
	 */
	public const ACTION_ASSET_REUSE = 'mangatica_art_studio_asset_reuse';

	/**
	 * 投稿作成（合成ページの標準投稿・公開用 Media への連携）の admin-post アクション。
	 */
	public const ACTION_POST = 'mangatica_art_studio_create_post';

	/**
	 * AI 品質評価（artstudio.evaluate）のキュー登録の admin-post アクション。
	 */
	public const ACTION_EVALUATE = 'mangatica_art_studio_evaluate';

	/**
	 * 文字合成の設定の保存（admin-post）アクション。
	 */
	public const ACTION_SETTINGS = 'mangatica_art_studio_save_settings';

	/**
	 * 必要なケイパビリティ（Core の権限モデル）。
	 */
	public const CAPABILITY = 'manage_mangatica_licenses';

	/**
	 * 作画ジョブ登録に必要なケイパビリティ。
	 */
	public const CAP_RENDER = 'generate_mangatica_episodes';

	/**
	 * ページ画像の出力に必要なケイパビリティ（Core のデータ出力と同じ）。
	 */
	public const CAP_EXPORT = 'manage_mangatica';

	/**
	 * Character Sheet 編集に必要なケイパビリティ（Core の人物編集と同じ）。
	 */
	public const CAP_SHEET = 'edit_mangatica_work';

	/**
	 * 視覚的編集（レイアウトの編集）に必要なケイパビリティ（Core のエピソード編集）。
	 */
	public const CAP_EDITOR = 'edit_mangatica_episodes';

	/**
	 * 投稿の作成（下書き）に必要なケイパビリティ（Core のエピソード編集と同じ）。
	 */
	public const CAP_POST = 'edit_mangatica_episodes';

	/**
	 * 公開として投稿するときに必要なケイパビリティ（Core の投稿公開と同じ）。
	 */
	public const CAP_PUBLISH = 'publish_mangatica_episodes';

	/**
	 * フックを登録する。
	 *
	 * @return void
	 */
	public static function registerHooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'addMenu' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'handleSave' ) );
		add_action( 'admin_post_' . self::ACTION_REFRESH, array( __CLASS__, 'handleRefresh' ) );
		add_action( 'admin_post_' . self::ACTION_SETTINGS, array( __CLASS__, 'handleSettings' ) );
		add_action( 'admin_post_' . self::ACTION_RENDER, array( __CLASS__, 'handleRender' ) );
		add_action( 'admin_post_' . self::ACTION_EVALUATE, array( __CLASS__, 'handleEvaluate' ) );
		add_action( 'admin_post_' . self::ACTION_EXPORT, array( __CLASS__, 'handleExport' ) );
		add_action( 'admin_post_' . self::ACTION_SHEET, array( __CLASS__, 'handleSheet' ) );
		add_action( 'admin_post_' . self::ACTION_ASSET_REUSE, array( __CLASS__, 'handleAssetReuse' ) );
		add_action( 'admin_post_' . self::ACTION_POST, array( __CLASS__, 'handlePost' ) );
		add_action( 'admin_post_' . self::ACTION_LAYOUT, array( __CLASS__, 'handleLayout' ) );
		add_action( 'admin_post_' . self::ACTION_LAYOUT_RESET, array( __CLASS__, 'handleLayoutReset' ) );
		add_action( 'admin_post_' . self::ACTION_PREVIEW, array( __CLASS__, 'handlePreview' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueueAssets' ) );
	}

	/**
	 * 管理メニューを登録する（Core の Mangatica メニューの次）。
	 *
	 * @return void
	 */
	public static function addMenu(): void {
		add_menu_page(
			esc_html__( 'Mangatica Art Studio', 'mangatica-art-studio' ),
			esc_html__( 'Mangatica Art Studio', 'mangatica-art-studio' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-images-alt2',
			59
		);
	}

	/**
	 * スタイルを読み込む（この画面のみ）。
	 *
	 * @param string $hook 現在の管理画面フック。
	 * @return void
	 */
	public static function enqueueAssets( $hook ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'mangatica-art-studio-admin',
			( defined( 'MANGATICA_ART_STUDIO_PLUGIN_URL' ) ? MANGATICA_ART_STUDIO_PLUGIN_URL : '' ) . 'assets/css/admin.css',
			array(),
			defined( 'MANGATICA_ART_STUDIO_VERSION' ) ? MANGATICA_ART_STUDIO_VERSION : '0.0.0'
		);
		wp_enqueue_script(
			'mangatica-art-studio-admin',
			( defined( 'MANGATICA_ART_STUDIO_PLUGIN_URL' ) ? MANGATICA_ART_STUDIO_PLUGIN_URL : '' ) . 'assets/js/admin.js',
			array(),
			defined( 'MANGATICA_ART_STUDIO_VERSION' ) ? MANGATICA_ART_STUDIO_VERSION : '0.0.0',
			true
		);
	}

	/**
	 * 画面を描画する。
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'この画面を表示する権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		$base = defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$file = $base . 'resources/templates/admin-license.php';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$model = self::model();
		include $file;
	}

	/**
	 * ライセンスキーを保存して検証する（admin-post）。
	 *
	 * @return void
	 */
	public static function handleSave(): void {
		self::guard( self::ACTION_SAVE );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() で nonce を検証済み。
		$license = isset( $_POST['mangatica_license_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mangatica_license_key'] ) ) : '';
		$license = trim( $license );
		Capabilities::setLicense( $license );
		self::redirect( '' === $license ? 'cleared' : 'saved' );
	}

	/**
	 * 今すぐ再検証する（admin-post）。
	 *
	 * @return void
	 */
	public static function handleRefresh(): void {
		self::guard( self::ACTION_REFRESH );
		Capabilities::refresh();
		self::redirect( 'refreshed' );
	}

	/**
	 * 文字合成の設定を保存する（admin-post）。
	 *
	 * @return void
	 */
	public static function handleSettings(): void {
		self::guard( self::ACTION_SETTINGS );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() で nonce を検証済み。
		$enabled = isset( $_POST['mangatica_lettering_enabled'] ) && '1' === (string) wp_unslash( (string) $_POST['mangatica_lettering_enabled'] );
		Settings::update( array( 'lettering_enabled' => $enabled ) );
		self::redirect( 'settings_saved' );
	}

	/**
	 * 作画ジョブを登録する（admin-post）。
	 *
	 * @return void
	 */
	public static function handleRender(): void {
		if ( ! current_user_can( self::CAP_RENDER ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_RENDER );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$mode = isset( $_POST['mangatica_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['mangatica_mode'] ) ) : 'panel';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$layout = isset( $_POST['mangatica_layout'] ) ? sanitize_key( wp_unslash( (string) $_POST['mangatica_layout'] ) ) : 'auto';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$rowsRaw = isset( $_POST['mangatica_rows'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mangatica_rows'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$panelNo = isset( $_POST['mangatica_panel_no'] ) ? absint( wp_unslash( (string) $_POST['mangatica_panel_no'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$regenerate = ! empty( $_POST['mangatica_regenerate'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$panelQuick = isset( $_POST['mangatica_panel_quick'] ) ? absint( wp_unslash( (string) $_POST['mangatica_panel_quick'] ) ) : 0;
		if ( $panelQuick > 0 ) {
			// コマ単位の個別再生成ボタンは常にコマ作画モードで実行する。
			$panelNo = $panelQuick;
			$mode    = 'panel';
		}

		if ( ! in_array( $mode, array( 'panel', 'page', 'hybrid', 'compose', 'cover' ), true ) ) {
			self::redirect( 'invalid_mode' );
		}
		if ( ! in_array( $layout, array( 'auto', '4koma', 'vertical', 'single', 'free' ), true ) ) {
			$layout = 'auto';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$pageSize = isset( $_POST['mangatica_page_size'] ) ? sanitize_key( wp_unslash( (string) $_POST['mangatica_page_size'] ) ) : 'default';
		if ( ! array_key_exists( $pageSize, PageLayout::pageSizes() ) ) {
			$pageSize = 'default';
		}
		$options = array( 'layout' => $layout, 'page_size' => $pageSize );
		if ( 'free' === $layout && '' !== trim( $rowsRaw ) ) {
			$parts = preg_split( '/[^0-9]+/', $rowsRaw );
			$rows  = array();
			foreach ( is_array( $parts ) ? $parts : array() as $part ) {
				$cells = (int) $part;
				if ( $cells > 0 ) {
					$rows[] = $cells;
				}
			}
			if ( ! empty( $rows ) ) {
				$options['rows'] = $rows;
			}
		}

		if ( 'panel' === $mode ) {
			if ( $panelNo > 0 ) {
				$options['panel_no']   = $panelNo;
				$options['regenerate'] = true;
			} elseif ( $regenerate ) {
				$options['regenerate'] = true;
			}
			$result = Pipeline::enqueuePanel( $episodeId, $options );
		} elseif ( 'page' === $mode ) {
			$options['mode'] = 'page';
			$result          = Pipeline::enqueuePage( $episodeId, $options );
		} elseif ( 'hybrid' === $mode ) {
			$options['mode'] = 'hybrid';
			$result          = Pipeline::enqueuePage( $episodeId, $options );
		} elseif ( 'cover' === $mode ) {
			$result = Pipeline::enqueueCover( $episodeId, $options );
		} else {
			$result = Pipeline::enqueueCompose( $episodeId, $options );
		}

		if ( is_wp_error( $result ) ) {
			$map    = array(
				'capability_denied' => 'license_inactive',
				'episode_not_found' => 'invalid_episode',
				'production_paused' => 'production_paused',
			);
			$notice = $map[ $result->get_error_code() ] ?? 'render_failed';
			self::redirect( $notice );
		}
		self::redirect( 'queued' );
	}

	/**
	 * AI 品質評価のジョブを登録する（admin-post・EXT-A05）。
	 *
	 * @return void
	 */
	public static function handleEvaluate(): void {
		if ( ! current_user_can( self::CAP_RENDER ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_EVALUATE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		$result    = Pipeline::enqueueEvaluation( $episodeId );
		if ( is_wp_error( $result ) ) {
			$map    = array(
				'capability_denied' => 'license_inactive',
				'episode_not_found' => 'invalid_episode',
				'production_paused' => 'production_paused',
			);
			$notice = $map[ $result->get_error_code() ] ?? 'evaluation_failed';
			self::redirect( $notice );
		}
		self::redirect( 'evaluation_queued' );
	}

	/**
	 * 合成済みのページ画像を出力する（admin-post・EXT-A05）。
	 *
	 * `mangatica_page_no` が 0 のときは全ページを ZIP、1 以上なら指定ページの画像 1 枚を返す。
	 * 既存データの読み出しのみで、AI・課金・契約判定を伴わない（契約終了後も出力できる）。
	 *
	 * @return void
	 */
	public static function handleExport(): void {
		if ( ! current_user_can( self::CAP_EXPORT ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_EXPORT );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$pageNo = isset( $_POST['mangatica_page_no'] ) ? absint( wp_unslash( (string) $_POST['mangatica_page_no'] ) ) : 0;

		if ( $pageNo > 0 ) {
			$page = PageExporter::readPage( $episodeId, $pageNo );
			if ( is_wp_error( $page ) ) {
				self::redirect( 'episode_not_found' === $page->get_error_code() ? 'invalid_episode' : 'export_failed' );
			}
			self::streamBytes( (string) $page['bytes'], (string) $page['mime'], (string) $page['filename'] );
		}

		$archive = PageExporter::createArchive( $episodeId );
		if ( is_wp_error( $archive ) ) {
			$map = array(
				'episode_not_found' => 'invalid_episode',
				'no_pages'          => 'no_pages',
			);
			self::redirect( $map[ $archive->get_error_code() ] ?? 'export_failed' );
		}
		self::streamFile( (string) $archive['path'], (string) $archive['mime'], (string) $archive['filename'] );
	}

	/**
	 * バイト列をダウンロードとして送信する（終了する）。
	 *
	 * @param string $bytes       送信するバイト列。
	 * @param string $mime        MIME タイプ。
	 * @param string $filename    ファイル名。
	 * @param string $disposition attachment（ダウンロード）または inline（プレビュー）。
	 * @return void
	 */
	private static function streamBytes( string $bytes, string $mime, string $filename, string $disposition = 'attachment' ): void {
		$disposition = 'inline' === $disposition ? 'inline' : 'attachment';
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . (string) strlen( $bytes ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 画像バイト列のダウンロード配信。
		exit;
	}

	/**
	 * 一時ファイルをダウンロードとして送信し、削除する（終了する）。
	 *
	 * @param string $path     一時ファイルのパス。
	 * @param string $mime     MIME タイプ。
	 * @param string $filename ファイル名。
	 * @return void
	 */
	private static function streamFile( string $path, string $mime, string $filename ): void {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== $size ) {
			header( 'Content-Length: ' . (string) $size );
		}
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- ダウンロード配信。
		wp_delete_file( $path );
		exit;
	}

	/**
	 * 合成済みページから標準投稿を作成する（admin-post）。
	 *
	 * 既存データの出力の一形態（画像出力と同じ）で、AI・課金・契約判定を伴わない。
	 * 既定は下書き。公開は権限（publish_mangatica_episodes）と明示指定があるときだけ。
	 *
	 * @return void
	 */
	public static function handlePost(): void {
		if ( ! current_user_can( self::CAP_POST ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_POST );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$status = isset( $_POST['mangatica_post_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['mangatica_post_status'] ) ) : PostPublisher::STATUS_DRAFT;
		if ( PostPublisher::STATUS_PUBLISH !== $status || ! current_user_can( self::CAP_PUBLISH ) ) {
			$status = PostPublisher::STATUS_DRAFT;
		}

		$result = PostPublisher::publish( $episodeId, $status );
		if ( is_wp_error( $result ) ) {
			$map = array(
				'episode_not_found' => 'invalid_episode',
				'work_not_found'    => 'invalid_episode',
				'no_pages'          => 'no_pages',
			);
			self::redirect( $map[ $result->get_error_code() ] ?? 'post_failed' );
		}
		$published = 'publish' === (string) $result['post_status'];
		if ( 'created' === (string) $result['mode'] ) {
			$notice = $published ? 'post_published' : 'post_created';
		} elseif ( 'updated' === (string) $result['mode'] ) {
			$notice = $published ? 'post_published' : 'post_updated';
		} else {
			$notice = $published ? 'post_published' : 'post_reused';
		}
		self::redirect( $notice );
	}

	/**
	 * Character Sheet 編集用の人物一覧（最新 5 作品・作品あたり 20 人まで）。
	 *
	 * @return array[] エスケープ済みの表示値。
	 */
	private static function sheetRows(): array {
		$rows = array();
		foreach ( WorkRepository::listAll( 5 ) as $work ) {
			$workId = (int) ( $work['id'] ?? 0 );
			$count  = 0;
			foreach ( CharacterSheet::getForWork( $workId ) as $sheet ) {
				if ( $count >= 20 ) {
					break;
				}
				$characterId = (int) ( $sheet['id'] ?? 0 );
				if ( $characterId <= 0 ) {
					continue;
				}
				++$count;
				$rows[] = array(
					'id'          => $characterId,
					'work_name'   => esc_html( (string) ( $work['name'] ?? '' ) ),
					'name'        => esc_html( (string) ( $sheet['name'] ?? '' ) ),
					'expressions' => esc_attr( implode( '、', is_array( $sheet['expressions'] ?? null ) ? $sheet['expressions'] : array() ) ),
					'costumes'    => esc_attr( implode( '、', is_array( $sheet['costumes'] ?? null ) ? $sheet['costumes'] : array() ) ),
					'turnaround'  => esc_attr( implode( '、', is_array( $sheet['turnaround'] ?? null ) ? $sheet['turnaround'] : array() ) ),
					'forbidden'   => esc_attr( implode( '、', is_array( $sheet['forbidden'] ?? null ) ? $sheet['forbidden'] : array() ) ),
					'notes'       => esc_textarea( (string) ( $sheet['notes'] ?? '' ) ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Asset Library の画面モデル（最新 5 作品の素材一覧と再利用の選択肢）。値はここでエスケープする。
	 *
	 * @return array[]
	 */
	private static function assetLibraryRows(): array {
		$works = array();
		foreach ( WorkRepository::listAll( AssetLibrary::MAX_WORKS ) as $work ) {
			$workId = (int) ( $work['id'] ?? 0 );
			if ( $workId <= 0 ) {
				continue;
			}
			$summary = AssetLibrary::summary( $workId );
			$assets  = array();
			foreach ( AssetLibrary::forWork( $workId ) as $asset ) {
				$assets[] = array(
					'id'             => (int) $asset['id'],
					'type_label'     => esc_html( $asset['type_label'] ),
					'name'           => esc_html( '' !== $asset['name'] ? $asset['name'] : __( '（名前なし）', 'mangatica-art-studio' ) ),
					'character_name' => esc_html( $asset['character_name'] ),
					'size'           => ( $asset['width'] > 0 && $asset['height'] > 0 ) ? esc_html( sprintf( '%d×%d', $asset['width'], $asset['height'] ) ) : '',
					'visibility'     => esc_html( 'public' === $asset['visibility'] ? __( '公開', 'mangatica-art-studio' ) : __( '非公開', 'mangatica-art-studio' ) ),
					'has_file'       => (bool) $asset['has_file'],
					'created_at'     => esc_html( '' !== $asset['created_at'] ? $asset['created_at'] : __( 'なし', 'mangatica-art-studio' ) ),
				);
			}
			$characters = array();
			foreach ( CharacterRepository::listByWork( $workId, '' ) as $character ) {
				$characterId = (int) ( $character['id'] ?? 0 );
				if ( $characterId > 0 ) {
					$characters[] = array(
						'id'   => $characterId,
						'name' => esc_html( (string) ( $character['name'] ?? '' ) ),
					);
				}
			}
			$works[] = array(
				'id'          => $workId,
				'name'        => esc_html( (string) ( $work['name'] ?? '' ) ),
				'summary'     => esc_html( self::assetSummaryText( $summary ) ),
				'total'       => (int) $summary['total'],
				'reusable'    => (int) $summary['reusable'],
				'assets'      => $assets,
				'has_assets'  => ! empty( $assets ),
				'characters'  => $characters,
				'can_reuse'   => ! empty( $characters ),
			);
		}
		return $works;
	}

	/**
	 * Asset Library の作品ごとの要約文（種別ごとの件数を含む）。
	 *
	 * @param array $summary AssetLibrary::summary() の結果。
	 * @return string
	 */
	private static function assetSummaryText( array $summary ): string {
		$parts = array();
		foreach ( $summary['types'] as $type => $count ) {
			$parts[] = AssetLibrary::typeLabel( (string) $type ) . ' ' . (int) $count;
		}
		$text = sprintf(
			/* translators: 1: total assets, 2: assets with files. */
			__( '素材 %1$d 件（ファイルあり %2$d 件）', 'mangatica-art-studio' ),
			(int) $summary['total'],
			(int) $summary['reusable']
		);
		if ( ! empty( $parts ) ) {
			$text .= ' — ' . implode( ' / ', $parts );
		}
		return $text;
	}

	/**
	 * 既存の素材を人物の基準画像として再利用する（admin-post・EXT-A04）。
	 *
	 * @return void
	 */
	public static function handleAssetReuse(): void {
		if ( ! current_user_can( self::CAP_SHEET ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_ASSET_REUSE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$workId      = isset( $_POST['mangatica_work_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_work_id'] ) ) : 0;
		$characterId = isset( $_POST['mangatica_character_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_character_id'] ) ) : 0;
		$assetId     = isset( $_POST['mangatica_asset_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_asset_id'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( is_wp_error( AssetLibrary::reuseAsReference( $workId, $characterId, $assetId ) ) ) {
			self::redirect( 'asset_reuse_failed' );
		}
		self::redirect( 'asset_reused' );
	}

	/**
	 * Character Sheet を保存する（admin-post・EXT-A04）。
	 *
	 * @return void
	 */
	public static function handleSheet(): void {
		if ( ! current_user_can( self::CAP_SHEET ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_SHEET );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$characterId = isset( $_POST['mangatica_character_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_character_id'] ) ) : 0;
		$fields      = self::sheetFields( wp_unslash( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = CharacterSheet::update( $characterId, $fields );
		if ( is_wp_error( $result ) ) {
			self::redirect( 'character_not_found' === $result->get_error_code() ? 'invalid_character' : 'sheet_failed' );
		}
		self::redirect( 'sheet_saved' );
	}

	/**
	 * POST から Character Sheet の入力項目を取り出す（保存前の値の正規化は CharacterSheet::update が行う）。
	 *
	 * @param array $source POST 相当の配列。
	 * @return array expressions / costumes / turnaround / forbidden / notes
	 */
	public static function sheetFields( array $source ): array {
		$map = array(
			'expressions' => 'mangatica_sheet_expressions',
			'costumes'    => 'mangatica_sheet_costumes',
			'turnaround'  => 'mangatica_sheet_turnaround',
			'forbidden'   => 'mangatica_sheet_forbidden',
			'notes'       => 'mangatica_sheet_notes',
		);
		$fields = array();
		foreach ( $map as $key => $name ) {
			$fields[ $key ] = isset( $source[ $name ] ) && is_scalar( $source[ $name ] ) ? (string) $source[ $name ] : '';
		}
		return $fields;
	}

	/**
	 * 視覚的編集（コマの位置・大きさ・吹き出しの位置）を保存し、ページの再合成を登録する（admin-post）。
	 *
	 * @return void
	 */
	public static function handleLayout(): void {
		if ( ! current_user_can( self::CAP_EDITOR ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_LAYOUT );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		$cells     = self::layoutFields( isset( $_POST['mangatica_cells'] ) ? wp_unslash( $_POST['mangatica_cells'] ) : array() );
		$bubbles   = self::layoutFields( isset( $_POST['mangatica_bubbles'] ) ? wp_unslash( $_POST['mangatica_bubbles'] ) : array() );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = VisualEditor::save( $episodeId, $cells, $bubbles );
		if ( is_wp_error( $result ) ) {
			$map = array(
				'capability_denied'  => 'license_inactive',
				'episode_not_found'  => 'invalid_episode',
				'storyboard_missing' => 'storyboard_missing',
			);
			self::redirect( $map[ $result->get_error_code() ] ?? 'invalid_layout', self::editorQuery( $episodeId ) );
		}
		self::redirect( 'layout_saved', self::editorQuery( $episodeId ) );
	}

	/**
	 * 視覚的編集の上書きを既定へ戻す（admin-post）。
	 *
	 * @return void
	 */
	public static function handleLayoutReset(): void {
		if ( ! current_user_can( self::CAP_EDITOR ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_LAYOUT_RESET );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer で検証済み。
		$episodeId = isset( $_POST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_POST['mangatica_episode_id'] ) ) : 0;
		$pageNo    = isset( $_POST['mangatica_page_no'] ) ? absint( wp_unslash( (string) $_POST['mangatica_page_no'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = VisualEditor::reset( $episodeId, $pageNo );
		if ( is_wp_error( $result ) ) {
			$map = array(
				'capability_denied'  => 'license_inactive',
				'episode_not_found'  => 'invalid_episode',
				'storyboard_missing' => 'storyboard_missing',
				'invalid_page_no'    => 'invalid_page',
			);
			self::redirect( $map[ $result->get_error_code() ] ?? 'layout_reset_failed', self::editorQuery( $episodeId ) );
		}
		self::redirect( 'layout_reset', self::editorQuery( $episodeId ) );
	}

	/**
	 * 編集画面のプレビュー用に合成済みページ画像を配信する（admin-post・GET）。
	 *
	 * 認証・権限・nonce（`_wpnonce`）を確認してから、非公開ストレージのページ画像だけを返す。
	 *
	 * @return void
	 */
	public static function handlePreview(): void {
		if ( ! current_user_can( self::CAP_EDITOR ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_PREVIEW );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- check_admin_referer で検証済み。
		$episodeId = isset( $_REQUEST['mangatica_episode_id'] ) ? absint( wp_unslash( (string) $_REQUEST['mangatica_episode_id'] ) ) : 0;
		$pageNo    = isset( $_REQUEST['mangatica_page_no'] ) ? absint( wp_unslash( (string) $_REQUEST['mangatica_page_no'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $episodeId <= 0 || $pageNo <= 0 ) {
			wp_die( esc_html__( 'プレビュー画像が見つかりません。', 'mangatica-art-studio' ), '', array( 'response' => 404 ) );
		}
		$page = PageExporter::readPage( $episodeId, $pageNo );
		if ( is_wp_error( $page ) ) {
			wp_die( esc_html__( 'プレビュー画像が見つかりません。', 'mangatica-art-studio' ), '', array( 'response' => 404 ) );
		}
		self::streamBytes( (string) $page['bytes'], (string) $page['mime'], (string) $page['filename'], 'inline' );
	}

	/**
	 * POST の入れ子配列（ページ → コマ → 箱、またはコマ → 箱）から位置の箱だけを取り出す。
	 *
	 * 値の検証（数値か・範囲か）は LayoutOverrides / VisualEditor が行う。
	 *
	 * @param mixed $raw 入力（mangatica_cells / mangatica_bubbles）。
	 * @return array
	 */
	public static function layoutFields( $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( isset( $value['x'], $value['y'], $value['w'], $value['h'] ) ) {
				$out[ (int) $key ] = array(
					'x' => is_scalar( $value['x'] ) ? (string) $value['x'] : '',
					'y' => is_scalar( $value['y'] ) ? (string) $value['y'] : '',
					'w' => is_scalar( $value['w'] ) ? (string) $value['w'] : '',
					'h' => is_scalar( $value['h'] ) ? (string) $value['h'] : '',
				);
				continue;
			}
			foreach ( $value as $subKey => $box ) {
				if ( ! is_array( $box ) || ! isset( $box['x'], $box['y'], $box['w'], $box['h'] ) ) {
					continue;
				}
				$out[ (int) $key ][ (int) $subKey ] = array(
					'x' => is_scalar( $box['x'] ) ? (string) $box['x'] : '',
					'y' => is_scalar( $box['y'] ) ? (string) $box['y'] : '',
					'w' => is_scalar( $box['w'] ) ? (string) $box['w'] : '',
					'h' => is_scalar( $box['h'] ) ? (string) $box['h'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * 権限と nonce を検証する。
	 *
	 * @param string $action アクション名。
	 * @return void
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'mangatica-art-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * 画面へ戻る。
	 *
	 * @param string $notice 通知コード。
	 * @param array  $extra  追加のクエリ引数（編集対象のエピソード等）。
	 * @return void
	 */
	private static function redirect( string $notice, array $extra = array() ): void {
		$url = add_query_arg(
			array_merge(
				array(
					'page'             => self::PAGE_SLUG,
					'mangatica_notice' => $notice,
				),
				$extra
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * 視覚的編集の画面へ戻るための追加引数（対象エピソードを保つ）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array
	 */
	private static function editorQuery( int $episodeId ): array {
		return $episodeId > 0 ? array( 'mangatica_edit_episode' => $episodeId ) : array();
	}

	/**
	 * テンプレートへ渡すモデルを組み立てる（値はここでエスケープする）。
	 *
	 * @return array
	 */
	private static function model(): array {
		$summary = Capabilities::summary();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用の通知コードのみ。
		$notice = isset( $_GET['mangatica_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['mangatica_notice'] ) ) : '';
		$canRender     = current_user_can( self::CAP_RENDER );
		$canEditLayout = current_user_can( self::CAP_EDITOR );
		$episodeList   = $canRender ? self::episodeList( $canEditLayout ) : array(
			'rows'   => array(),
			'paging' => self::episodePaging( 1, 1, 0 ),
		);
		$renderEpisodes = $episodeList['rows'];
		$episodePaging  = $episodeList['paging'];
		$canSheet       = current_user_can( self::CAP_SHEET );
		$sheetRows      = $canSheet ? self::sheetRows() : array();
		$assetRows      = $canSheet ? self::assetLibraryRows() : array();
		$editEpisodeId  = 0;
		if ( $canEditLayout ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用のエピソード ID のみ。
			$editEpisodeId = isset( $_GET['mangatica_edit_episode'] ) ? absint( wp_unslash( (string) $_GET['mangatica_edit_episode'] ) ) : 0;
		}
		$editor    = ( $canEditLayout && $editEpisodeId > 0 ) ? self::editorModel( $editEpisodeId ) : null;
		$activeTab = self::activeTab( $editEpisodeId );
		return array(
			'page_title'     => esc_html__( 'Art Studio ライセンス', 'mangatica-art-studio' ),
			'page_desc'      => esc_html__( 'Art Studio の利用には、販売サイトで発行されたライセンスキーが必要です。ライセンスは契約の期限日まで有効です（猶予期間はありません）。', 'mangatica-art-studio' ),
			'notice'         => self::notice( $notice ),
			'has_license'    => (bool) $summary['has_license'],
			'license'        => esc_html( $summary['license'] ),
			'state'          => esc_attr( $summary['state'] ),
			'state_label'    => esc_html( self::stateLabel( $summary['state'] ) ),
			'product'        => esc_html( '' !== $summary['product'] ? $summary['product'] : __( 'なし', 'mangatica-art-studio' ) ),
			'expires_at'     => esc_html( null !== $summary['expires_at'] ? $summary['expires_at'] : __( 'なし', 'mangatica-art-studio' ) ),
			'verified_at'    => esc_html( self::formatTime( (int) $summary['verified_at'] ) ),
			'attempted_at'   => esc_html( self::formatTime( (int) $summary['attempted_at'] ) ),
			'last_error'     => esc_html( $summary['last_error'] ),
			'has_error'      => '' !== $summary['last_error'],
			'form_action'    => esc_url( admin_url( 'admin-post.php' ) ),
			'action_save'    => esc_attr( self::ACTION_SAVE ),
			'action_refresh' => esc_attr( self::ACTION_REFRESH ),
			'nonce_save'     => esc_attr( wp_create_nonce( self::ACTION_SAVE ) ),
			'nonce_refresh'  => esc_attr( wp_create_nonce( self::ACTION_REFRESH ) ),
			'field_name'     => 'mangatica_license_key',
			'can_render'     => $canRender,
			'render_episodes' => $renderEpisodes,
			'has_episodes'   => ! empty( $renderEpisodes ),
			'episode_paging' => $episodePaging,
			'tabs'           => self::tabOptions( $activeTab ),
			'active_tab'     => esc_attr( $activeTab ),
			'render_action'  => esc_attr( self::ACTION_RENDER ),
			'render_nonce'   => esc_attr( wp_create_nonce( self::ACTION_RENDER ) ),
			'evaluate_action' => esc_attr( self::ACTION_EVALUATE ),
			'evaluate_nonce'  => esc_attr( wp_create_nonce( self::ACTION_EVALUATE ) ),
			'can_export'     => current_user_can( self::CAP_EXPORT ),
			'export_action'  => esc_attr( self::ACTION_EXPORT ),
			'export_nonce'   => esc_attr( wp_create_nonce( self::ACTION_EXPORT ) ),
			'can_post'       => current_user_can( self::CAP_POST ),
			'can_publish'    => current_user_can( self::CAP_PUBLISH ),
			'post_action'    => esc_attr( self::ACTION_POST ),
			'post_nonce'     => esc_attr( wp_create_nonce( self::ACTION_POST ) ),
			'can_edit_sheet' => $canSheet,
			'sheets'         => $sheetRows,
			'has_sheets'     => ! empty( $sheetRows ),
			'sheet_action'   => esc_attr( self::ACTION_SHEET ),
			'sheet_nonce'    => esc_attr( wp_create_nonce( self::ACTION_SHEET ) ),
			'can_manage_assets' => $canSheet,
			'asset_works'       => $assetRows,
			'has_asset_works'   => ! empty( $assetRows ),
			'asset_action'      => esc_attr( self::ACTION_ASSET_REUSE ),
			'asset_nonce'       => esc_attr( wp_create_nonce( self::ACTION_ASSET_REUSE ) ),
			'mode_options'   => self::modeOptions(),
			'layout_options'    => self::layoutOptions(),
			'page_size_options' => self::pageSizeOptions(),
			'can_edit_layout'     => $canEditLayout,
			'editor'              => $editor,
			'has_editor'          => is_array( $editor ),
			'editor_action'       => esc_attr( self::ACTION_LAYOUT ),
			'editor_reset_action' => esc_attr( self::ACTION_LAYOUT_RESET ),
			'editor_nonce'        => esc_attr( wp_create_nonce( self::ACTION_LAYOUT ) ),
			'editor_reset_nonce'  => esc_attr( wp_create_nonce( self::ACTION_LAYOUT_RESET ) ),
			'settings_action'     => esc_attr( self::ACTION_SETTINGS ),
			'settings_nonce'      => esc_attr( wp_create_nonce( self::ACTION_SETTINGS ) ),
			'lettering_enabled'   => Settings::isLetteringEnabled(),
			'lettering_checked'   => Settings::isLetteringEnabled() ? ' checked="checked"' : '',
			'lettering_field'     => 'mangatica_lettering_enabled',
			'font_source'         => esc_html( self::fontSourceLabel() ),
		);
	}

	/**
	 * 使用するフォントの表示名を返す。
	 *
	 * @return string
	 */
	private static function fontSourceLabel(): string {
		$source = Lettering::fontSource();
		if ( 'custom' === $source ) {
			return __( '個別指定のフォント（フィルタで指定）', 'mangatica-art-studio' );
		}
		if ( 'bundled' === $source ) {
			return __( '同梱の やさしさアンチック（IPA Font License v1.0）', 'mangatica-art-studio' );
		}
		return __( 'なし（文字合成できません）', 'mangatica-art-studio' );
	}

	/**
	 * 視覚的編集の画面モデルを組み立てる（値はここでエスケープする）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array|null モデル（対象が無い・ネームが無い場合は null）。
	 */
	private static function editorModel( int $episodeId ): ?array {
		$model = VisualEditor::model( $episodeId );
		if ( is_wp_error( $model ) ) {
			return null;
		}
		$episode      = EpisodeRepository::get( $episodeId );
		$episodeTitle = trim( (string) ( $episode['title'] ?? '' ) );
		if ( '' === $episodeTitle ) {
			$episodeTitle = sprintf( __( '第%d話', 'mangatica-art-studio' ), (int) ( $episode['episode_number'] ?? 0 ) );
		}
		$work  = $episode ? WorkRepository::get( (int) $episode['work_id'] ) : null;
		$title = trim( (string) ( $work['name'] ?? '' ) );
		$pages = array();
		foreach ( $model['pages'] as $page ) {
			$pageNo    = (int) $page['page_no'];
			$panelsOut = array();
			foreach ( $page['panels'] as $panel ) {
				$cell   = $panel['cell'];
				$bubble = $panel['bubble'];
				$panelsOut[] = array(
					'no'                => (int) $panel['no'],
					'overridden'        => ! empty( $panel['overridden'] ),
					'bubble_overridden' => ! empty( $panel['bubble_overridden'] ),
					'has_text'          => ! empty( $panel['has_text'] ),
					'text'              => esc_html( (string) $panel['text'] ),
					'x'                 => esc_attr( self::coord( $cell['x'] ) ),
					'y'                 => esc_attr( self::coord( $cell['y'] ) ),
					'w'                 => esc_attr( self::coord( $cell['w'] ) ),
					'h'                 => esc_attr( self::coord( $cell['h'] ) ),
					'bubble_x'          => esc_attr( self::coord( $bubble['x'] ) ),
					'bubble_y'          => esc_attr( self::coord( $bubble['y'] ) ),
					'bubble_w'          => esc_attr( self::coord( $bubble['w'] ) ),
					'bubble_h'          => esc_attr( self::coord( $bubble['h'] ) ),
					'style'             => esc_attr( self::percentStyle( $cell ) ),
					'bubble_style'      => esc_attr( self::percentStyle( $bubble ) ),
				);
			}
			$preview = '';
			if ( ! empty( $page['has_image'] ) ) {
				$preview = add_query_arg(
					array(
						'action'              => self::ACTION_PREVIEW,
						'mangatica_episode_id' => $episodeId,
						'mangatica_page_no'   => $pageNo,
						'_wpnonce'            => wp_create_nonce( self::ACTION_PREVIEW ),
					),
					admin_url( 'admin-post.php' )
				);
			}
			$pages[] = array(
				'page_no'      => $pageNo,
				'width'        => (int) $page['width'],
				'height'       => (int) $page['height'],
				'aspect_style' => esc_attr( sprintf( 'aspect-ratio: %d / %d;', (int) $page['width'], (int) $page['height'] ) ),
				'has_image'    => ! empty( $page['has_image'] ),
				'preview_url'  => esc_url( $preview ),
				'panels'       => $panelsOut,
			);
		}
		return array(
			'episode_id'    => $episodeId,
			'episode_title' => esc_html( '' !== $title ? $title . ' / ' . $episodeTitle : $episodeTitle ),
			'layout_label'  => esc_html( PageLayout::layoutLabel( (string) $model['layout'] ) ),
			'panel_total'   => (int) $model['panel_total'],
			'pages'         => $pages,
			'has_pages'     => ! empty( $pages ),
		);
	}

	/**
	 * 正規化座標を入力欄用の文字列（4 桁）へ変換する。
	 *
	 * @param float $value 正規化値（0〜1）。
	 * @return string
	 */
	private static function coord( float $value ): string {
		return number_format( max( 0.0, min( 1.0, $value ) ), 4, '.', '' );
	}

	/**
	 * 正規化座標（x / y / w / h）からインラインの配置スタイル（%）を組み立てる。
	 *
	 * @param array $box 正規化座標。
	 * @return string
	 */
	private static function percentStyle( array $box ): string {
		return sprintf(
			'left:%.4F%%;top:%.4F%%;width:%.4F%%;height:%.4F%%',
			(float) ( $box['x'] ?? 0 ) * 100,
			(float) ( $box['y'] ?? 0 ) * 100,
			(float) ( $box['w'] ?? 1 ) * 100,
			(float) ( $box['h'] ?? 1 ) * 100
		);
	}

	/**
	 * 状態コードを日本語ラベルへ変換する。
	 *
	 * @param string $state 状態コード。
	 * @return string
	 */
	private static function stateLabel( string $state ): string {
		switch ( $state ) {
			case Status::STATE_ACTIVE:
				return __( '有効', 'mangatica-art-studio' );
			case Status::STATE_EXPIRED:
				return __( '期限切れ', 'mangatica-art-studio' );
			case Status::STATE_MISMATCH:
				return __( '製品不一致（Art Studio 用のライセンスではありません）', 'mangatica-art-studio' );
			case Status::STATE_UNVERIFIED:
				return __( '期限を確認できません', 'mangatica-art-studio' );
			case Status::STATE_NONE:
				return __( '未設定', 'mangatica-art-studio' );
			default:
				return $state;
		}
	}

	/**
	 * 投稿状態コードをラベルへ変換する（Art Studio の投稿の表示用）。
	 *
	 * @param string $status 投稿状態。
	 * @return string
	 */
	private static function postStatusLabel( string $status ): string {
		switch ( $status ) {
			case 'publish':
				return __( '公開', 'mangatica-art-studio' );
			case 'draft':
				return __( '下書き', 'mangatica-art-studio' );
			case 'pending':
				return __( '承認待ち', 'mangatica-art-studio' );
			case 'future':
				return __( '予約公開', 'mangatica-art-studio' );
			case 'private':
				return __( '非公開', 'mangatica-art-studio' );
			default:
				return $status;
		}
	}

	/**
	 * 通知コードをメッセージへ変換する。
	 *
	 * @param string $code 通知コード。
	 * @return string エスケープ済みメッセージ（無ければ空文字）。
	 */
	private static function notice( string $code ): string {
		switch ( $code ) {
			case 'saved':
				return esc_html__( 'ライセンスキーを保存し、検証を実行しました。', 'mangatica-art-studio' );
			case 'cleared':
				return esc_html__( 'ライセンスキーを削除しました。', 'mangatica-art-studio' );
			case 'refreshed':
				return esc_html__( '再検証を実行しました。', 'mangatica-art-studio' );
			case 'queued':
				return esc_html__( '作画ジョブをキューに登録しました。Cron で実行されます。', 'mangatica-art-studio' );
			case 'evaluation_queued':
				return esc_html__( 'AI 品質評価のジョブをキューに登録しました。Cron で実行されます。', 'mangatica-art-studio' );
			case 'evaluation_failed':
				return esc_html__( 'AI 品質評価のジョブを登録できませんでした。', 'mangatica-art-studio' );
			case 'license_inactive':
				return esc_html__( 'Art Studio のライセンスが有効ではありません。ライセンスを確認してください。', 'mangatica-art-studio' );
			case 'invalid_episode':
				return esc_html__( '対象のエピソードが見つかりません。', 'mangatica-art-studio' );
			case 'production_paused':
				return esc_html__( '制作は停止中です。自動運営画面で再開してから実行してください。', 'mangatica-art-studio' );
			case 'invalid_mode':
				return esc_html__( '作画モードの指定が不正です。', 'mangatica-art-studio' );
			case 'render_failed':
				return esc_html__( '作画ジョブを登録できませんでした。', 'mangatica-art-studio' );
			case 'no_pages':
				return esc_html__( '出力できるページ画像がありません。先に作画とページ合成を実行してください。', 'mangatica-art-studio' );
			case 'export_failed':
				return esc_html__( '画像を出力できませんでした。', 'mangatica-art-studio' );
			case 'sheet_saved':
				return esc_html__( 'Character Sheet を保存しました。', 'mangatica-art-studio' );
			case 'invalid_character':
				return esc_html__( '人物が見つかりません。', 'mangatica-art-studio' );
			case 'sheet_failed':
				return esc_html__( 'Character Sheet を保存できませんでした。', 'mangatica-art-studio' );
			case 'asset_reused':
				return esc_html__( '素材を人物の基準画像として再利用しました。', 'mangatica-art-studio' );
			case 'asset_reuse_failed':
				return esc_html__( '素材を基準画像として再利用できませんでした。', 'mangatica-art-studio' );
			case 'layout_saved':
				return esc_html__( 'レイアウトの編集を保存し、ページの再合成をキューに登録しました。', 'mangatica-art-studio' );
			case 'layout_reset':
				return esc_html__( 'レイアウトの上書きを削除し、既定のレイアウトへ戻しました。ページの再合成をキューに登録しました。', 'mangatica-art-studio' );
			case 'invalid_layout':
				return esc_html__( 'レイアウトの指定が不正です（位置は 0〜1 の数値、幅と高さは 5% 以上にしてください）。', 'mangatica-art-studio' );
			case 'layout_reset_failed':
				return esc_html__( 'レイアウトの上書きを戻せませんでした。', 'mangatica-art-studio' );
			case 'invalid_page':
				return esc_html__( 'ページ番号が不正です。', 'mangatica-art-studio' );
			case 'storyboard_missing':
				return esc_html__( 'ネームがありません。先に Core でネームを生成してください。', 'mangatica-art-studio' );
			case 'post_created':
				return esc_html__( '合成済みページから投稿を作成しました（下書き）。', 'mangatica-art-studio' );
			case 'post_updated':
				return esc_html__( '投稿の内容を更新しました（下書き）。', 'mangatica-art-studio' );
			case 'post_published':
				return esc_html__( '投稿を作成・公開しました。', 'mangatica-art-studio' );
			case 'post_reused':
				return esc_html__( '投稿は最新の内容です（変更はありません）。', 'mangatica-art-studio' );
			case 'post_failed':
				return esc_html__( '投稿を作成できませんでした。', 'mangatica-art-studio' );
			case 'settings_saved':
				return esc_html__( '文字合成の設定を保存しました。', 'mangatica-art-studio' );
			default:
				return '';
		}
	}

	/**
	 * UNIX 時刻を UTC の表示用文字列へ変換する。
	 *
	 * @param int $timestamp UNIX 時刻。
	 * @return string
	 */
	private static function formatTime( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'なし', 'mangatica-art-studio' );
		}
		return (string) wp_date( 'Y-m-d H:i', $timestamp, new \DateTimeZone( 'UTC' ) ) . ' UTC';
	}

	/**
	 * 作画対象のエピソード一覧（全作品横断のページング）を表示用に整形する。
	 *
	 * @param bool $withEditLink レイアウト編集へのリンクを含めるか。
	 * @return array rows（表示行） / paging（ページング表示モデル）。
	 */
	private static function episodeList( bool $withEditLink = false ): array {
		$perPage = self::EPISODES_PER_PAGE;
		if ( ! class_exists( EpisodeRepository::class ) || ! method_exists( EpisodeRepository::class, 'listAll' ) || ! method_exists( EpisodeRepository::class, 'countAll' ) ) {
			// Core が古く全件ページングの口が無い場合は、従来どおり最新のエピソードだけを表示する（ページングなし）。
			$items = array();
			foreach ( WorkRepository::listAll( 5 ) as $work ) {
				foreach ( EpisodeRepository::listByWork( (int) $work['id'], 10 ) as $episode ) {
					$items[] = array(
						'episode'   => $episode,
						'work_name' => (string) $work['name'],
					);
				}
			}
			usort(
				$items,
				static function ( array $a, array $b ): int {
					return (int) ( $b['episode']['id'] ?? 0 ) <=> (int) ( $a['episode']['id'] ?? 0 );
				}
			);
			$rows = array();
			foreach ( array_slice( $items, 0, $perPage ) as $item ) {
				$rows[] = self::renderEpisodeRow( $item['episode'], (string) $item['work_name'], $withEditLink );
			}
			return array(
				'rows'   => $rows,
				'paging' => self::episodePaging( 1, 1, count( $rows ) ),
			);
		}
		$total      = EpisodeRepository::countAll();
		$totalPages = max( 1, (int) ceil( $total / $perPage ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用のページ番号のみ。
		$requested = isset( $_GET[ self::QUERY_EPISODES_PAGE ] ) ? absint( wp_unslash( (string) $_GET[ self::QUERY_EPISODES_PAGE ] ) ) : 1;
		$page      = max( 1, min( $totalPages, $requested ) );
		$items     = array();
		$workNames = array();
		foreach ( EpisodeRepository::listAll( $perPage, ( $page - 1 ) * $perPage ) as $episode ) {
			$workId = (int) ( $episode['work_id'] ?? 0 );
			if ( ! isset( $workNames[ $workId ] ) ) {
				$work                 = $workId > 0 ? WorkRepository::get( $workId ) : null;
				$workNames[ $workId ] = (string) ( $work['name'] ?? '' );
			}
			$items[] = array(
				'episode'   => $episode,
				'work_name' => $workNames[ $workId ],
			);
		}
		$rows = array();
		foreach ( $items as $item ) {
			$rows[] = self::renderEpisodeRow( $item['episode'], (string) $item['work_name'], $withEditLink );
		}
		return array(
			'rows'   => $rows,
			'paging' => self::episodePaging( $page, $totalPages, $total ),
		);
	}

	/**
	 * エピソード 1 件分の表示行を組み立てる（値はここでエスケープする）。
	 *
	 * @param array  $episode      エピソード行。
	 * @param string $workName     作品名。
	 * @param bool   $withEditLink レイアウト編集へのリンクを含めるか。
	 * @return array エスケープ済みの表示値。
	 */
	private static function renderEpisodeRow( array $episode, string $workName, bool $withEditLink = false ): array {
		$episodeId = (int) ( $episode['id'] ?? 0 );
			$story     = EpisodeRepository::decodeField( $episode, 'storyboard' );
			$panelTotal = isset( $story['panels'] ) && is_array( $story['panels'] ) ? count( $story['panels'] ) : 0;
			$art       = RenderState::get( $episodeId );
			$panelDone = 0;
			foreach ( isset( $art['panels'] ) && is_array( $art['panels'] ) ? $art['panels'] : array() as $panel ) {
				if ( is_array( $panel ) && ! empty( $panel['asset_id'] ) ) {
					++$panelDone;
				}
			}
			$pageDone = 0;
			foreach ( isset( $art['pages'] ) && is_array( $art['pages'] ) ? $art['pages'] : array() as $page ) {
				if ( is_array( $page ) && ! empty( $page['asset_id'] ) ) {
					++$pageDone;
				}
			}
			$episodeTitle = trim( (string) ( $episode['title'] ?? '' ) );
			if ( '' === $episodeTitle ) {
				$episodeTitle = sprintf( __( '第%d話', 'mangatica-art-studio' ), (int) ( $episode['episode_number'] ?? 0 ) );
			}
			$summary = sprintf(
				__( '方式: %1$s・コマ %2$d / %3$d・ページ %4$d・表紙 %5$s', 'mangatica-art-studio' ),
				self::modeLabel( (string) ( $art['mode'] ?? '' ) ),
				$panelDone,
				$panelTotal,
				$pageDone,
				! empty( $art['cover']['asset_id'] ) ? __( 'あり', 'mangatica-art-studio' ) : __( 'なし', 'mangatica-art-studio' )
			);
			$panelNumbers = array();
			for ( $pn = 1; $pn <= min( $panelTotal, 12 ); $pn++ ) {
				$panelNumbers[] = (string) $pn;
			}
			$exportPages = array();
			foreach ( PageExporter::pages( $episodeId ) as $exportPage ) {
				$exportPages[] = array(
					'page_no' => (string) (int) $exportPage['page_no'],
					'label'   => sprintf( __( 'p.%d', 'mangatica-art-studio' ), (int) $exportPage['page_no'] ),
				);
			}
			$editUrl = '';
			if ( $withEditLink ) {
				$editUrl = add_query_arg(
					array(
						'page'                    => self::PAGE_SLUG,
						'mangatica_edit_episode' => $episodeId,
						self::QUERY_TAB           => 'render',
					),
					admin_url( 'admin.php' )
				) . '#mangatica-layout-editor';
			}
			$postId   = (int) ( $art['publication']['post_id'] ?? 0 );
			$post     = $postId > 0 ? get_post( $postId ) : null;
			$hasPost  = $post && 'post' === (string) $post->post_type && 'trash' !== (string) $post->post_status;
			$postEdit = $hasPost ? (string) get_edit_post_link( $postId ) : '';
		return array(
			'id'        => $episodeId,
			'title'     => esc_html( $workName . ' / ' . $episodeTitle ),
			'status'    => esc_html( (string) ( $episode['production_status'] ?? '' ) ),
			'summary'   => esc_html( $summary ),
			'evaluation_label' => esc_html(
				self::evaluationLabel(
					isset( $art['evaluation'] ) && is_array( $art['evaluation'] ) ? $art['evaluation'] : array(),
					Evaluation::isCurrent( $art )
				)
			),
			'pages'         => $exportPages,
			'has_pages'     => ! empty( $exportPages ),
			'panel_numbers' => $panelNumbers,
			'can_edit'      => $withEditLink,
			'edit_url'      => esc_url( $editUrl ),
			'has_post'          => (bool) $hasPost,
			'post_edit_url'     => esc_url( $postEdit ),
			'post_state_label'  => esc_html( $hasPost ? self::postStatusLabel( (string) $post->post_status ) : '' ),
			'post_button_label' => $hasPost ? esc_html__( '投稿を更新', 'mangatica-art-studio' ) : esc_html__( '投稿を作成', 'mangatica-art-studio' ),
		);
	}

	/**
	 * エピソード一覧のページング表示モデルを組み立てる（値はここでエスケープする）。
	 *
	 * @param int $page       現在ページ（1 以上）。
	 * @param int $totalPages 総ページ数（1 以上）。
	 * @param int $total      総件数。
	 * @return array
	 */
	private static function episodePaging( int $page, int $totalPages, int $total ): array {
		$page    = max( 1, min( $totalPages, $page ) );
		$perPage = self::EPISODES_PER_PAGE;
		$from    = $total > 0 ? ( ( $page - 1 ) * $perPage ) + 1 : 0;
		$to      = min( $total, $page * $perPage );
		$prevUrl = '';
		$nextUrl = '';
		if ( $page > 1 ) {
			$prevUrl = add_query_arg(
				array(
					'page'                    => self::PAGE_SLUG,
					self::QUERY_TAB           => 'render',
					self::QUERY_EPISODES_PAGE => $page - 1,
				),
				admin_url( 'admin.php' )
			);
		}
		if ( $page < $totalPages ) {
			$nextUrl = add_query_arg(
				array(
					'page'                    => self::PAGE_SLUG,
					self::QUERY_TAB           => 'render',
					self::QUERY_EPISODES_PAGE => $page + 1,
				),
				admin_url( 'admin.php' )
			);
		}
		return array(
			'page'        => $page,
			'per_page'    => $perPage,
			'total'       => $total,
			'total_pages' => $totalPages,
			'has_prev'    => $page > 1,
			'has_next'    => $page < $totalPages,
			'prev_url'    => esc_url( $prevUrl ),
			'next_url'    => esc_url( $nextUrl ),
			'range_label' => esc_html(
				sprintf(
					/* translators: 1: first item number, 2: last item number, 3: total items. */
					__( '全 %3$d 件中 %1$d〜%2$d 件', 'mangatica-art-studio' ),
					(int) $from,
					(int) $to,
					(int) $total
				)
			),
			'page_label'  => esc_html(
				sprintf(
					/* translators: 1: current page, 2: total pages. */
					__( '%1$d / %2$d ページ', 'mangatica-art-studio' ),
					(int) $page,
					(int) $totalPages
				)
			),
		);
	}

	/**
	 * タブの選択肢（エスケープ済み）。現在のタブに active を付ける。
	 *
	 * @param string $activeTab 現在のタブのキー。
	 * @return array[]
	 */
	private static function tabOptions( string $activeTab ): array {
		$tabs = array(
			'license'  => __( 'ライセンス', 'mangatica-art-studio' ),
			'settings' => __( '設定', 'mangatica-art-studio' ),
			'assets'   => __( '素材・人物', 'mangatica-art-studio' ),
			'render'   => __( '作画', 'mangatica-art-studio' ),
		);
		$out  = array();
		foreach ( $tabs as $key => $label ) {
			$out[] = array(
				'key'    => (string) $key,
				'label'  => esc_html( $label ),
				'active' => (string) $key === $activeTab,
			);
		}
		return $out;
	}

	/**
	 * 初期表示するタブのキーを決める（GET のタブ指定、またはレイアウト編集対象から）。
	 *
	 * @param int $editEpisodeId レイアウト編集対象のエピソード ID（0 なら未指定）。
	 * @return string
	 */
	private static function activeTab( int $editEpisodeId ): string {
		if ( $editEpisodeId > 0 ) {
			return 'render';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示するタブの指定のみ。
		$requested = isset( $_GET[ self::QUERY_TAB ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::QUERY_TAB ] ) ) : '';
		return in_array( $requested, array( 'license', 'settings', 'assets', 'render' ), true ) ? $requested : 'license';
	}

	/**
	 * 作画モードの選択肢（エスケープ済み）。
	 *
	 * @return array[]
	 */
	private static function modeOptions(): array {
		return array(
			array(
				'value' => 'panel',
				'label' => esc_html__( 'コマ作画（コマごとに生成し合成）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'page',
				'label' => esc_html__( 'ページ作画（1ページを一括生成）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'hybrid',
				'label' => esc_html__( 'ハイブリッドのベース作画（上からコマだけ再生成）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'compose',
				'label' => esc_html__( 'ページ合成のみ（再合成）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'cover',
				'label' => esc_html__( '表紙（カバー画像）', 'mangatica-art-studio' ),
			),
		);
	}

	/**
	 * レイアウトの選択肢（エスケープ済み）。
	 *
	 * @return array[]
	 */
	private static function layoutOptions(): array {
		return array(
			array(
				'value' => 'auto',
				'label' => esc_html__( '自動（作品形式に合わせる）', 'mangatica-art-studio' ),
			),
			array(
				'value' => '4koma',
				'label' => esc_html__( '4コマ（縦並び・上から下）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'vertical',
				'label' => esc_html__( '縦読み（1列）', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'single',
				'label' => esc_html__( '1コマ', 'mangatica-art-studio' ),
			),
			array(
				'value' => 'free',
				'label' => esc_html__( '自由レイアウト（行ごとのコマ数を指定）', 'mangatica-art-studio' ),
			),
		);
	}

	/**
	 * 規定ページサイズの選択肢（エスケープ済み）。
	 *
	 * @return array[]
	 */
	private static function pageSizeOptions(): array {
		$labels = array(
			'default'  => __( 'レイアウト既定', 'mangatica-art-studio' ),
			'tankobon' => __( 'マンガ単行本（1088×1536）', 'mangatica-art-studio' ),
		);
		$options = array();
		foreach ( PageLayout::pageSizes() as $value => $size ) {
			$options[] = array(
				'value' => $value,
				'label' => esc_html( $labels[ $value ] ?? $value ),
			);
		}
		return $options;
	}

	/**
	 * AI 品質評価（artstudio.evaluate）の状態ラベルを組み立てる。
	 *
	 * @param array $evaluation 評価結果（status / score / reason 等）。
	 * @param bool  $current    現在のページに対する評価か（false なら再評価が必要と添える）。
	 * @return string 未エスケープの表示文字列（呼び出し側で esc_html する）。
	 */
	public static function evaluationLabel( array $evaluation, bool $current = true ): string {
		$status = isset( $evaluation['status'] ) ? (string) $evaluation['status'] : '';
		$score  = isset( $evaluation['score'] ) && is_numeric( $evaluation['score'] ) ? (int) $evaluation['score'] : null;
		$reason = isset( $evaluation['reason'] ) ? (string) $evaluation['reason'] : '';
		switch ( $status ) {
			case 'passed':
				$label = null !== $score
					? sprintf( /* translators: %d: score. */ __( 'AI 品質評価: 合格（%d 点）', 'mangatica-art-studio' ), $score )
					: __( 'AI 品質評価: 合格', 'mangatica-art-studio' );
				break;
			case 'warning':
				$label = null !== $score
					? sprintf( /* translators: %d: score. */ __( 'AI 品質評価: 警告（%d 点）', 'mangatica-art-studio' ), $score )
					: __( 'AI 品質評価: 警告', 'mangatica-art-studio' );
				break;
			case 'failed':
				$label = null !== $score
					? sprintf( /* translators: %d: score. */ __( 'AI 品質評価: 不合格（%d 点）', 'mangatica-art-studio' ), $score )
					: __( 'AI 品質評価: 不合格', 'mangatica-art-studio' );
				break;
			case 'unverified':
				$label = '' !== $reason
					? sprintf( /* translators: %s: reason. */ __( 'AI 品質評価: 未確認（%s）', 'mangatica-art-studio' ), self::evaluationReasonLabel( $reason ) )
					: __( 'AI 品質評価: 未確認', 'mangatica-art-studio' );
				break;
			case 'skipped':
				$label = '' !== $reason
					? sprintf( /* translators: %s: reason. */ __( 'AI 品質評価: スキップ（%s）', 'mangatica-art-studio' ), self::evaluationReasonLabel( $reason ) )
					: __( 'AI 品質評価: スキップ', 'mangatica-art-studio' );
				break;
			default:
				return __( 'AI 品質評価: 未実施', 'mangatica-art-studio' );
		}
		if ( ! $current ) {
			$label .= __( '（ページ更新後のため再評価が必要）', 'mangatica-art-studio' );
		}
		return $label;
	}

	/**
	 * AI 品質評価の理由コードをラベルへ変換する。
	 *
	 * @param string $reason 理由コード。
	 * @return string
	 */
	private static function evaluationReasonLabel( string $reason ): string {
		switch ( $reason ) {
			case 'disabled':
				return __( 'AI 品質評価が無効', 'mangatica-art-studio' );
			case 'ai_unavailable':
				return __( 'AI 未接続', 'mangatica-art-studio' );
			case 'image_unavailable':
				return __( 'ページ画像なし', 'mangatica-art-studio' );
			case 'vision_unavailable':
				return __( '画像分析に対応していない', 'mangatica-art-studio' );
			case 'budget_exceeded':
				return __( '予算不足', 'mangatica-art-studio' );
			case 'no_pages':
				return __( 'ページ未合成', 'mangatica-art-studio' );
			case 'task_missing':
				return __( 'タスク未登録', 'mangatica-art-studio' );
			default:
				return $reason;
		}
	}

	/**
	 * 作画モードの状態コードを日本語ラベルへ変換する。
	 *
	 * @param string $mode 状態コード。
	 * @return string
	 */
	private static function modeLabel( string $mode ): string {
		switch ( $mode ) {
			case 'panel':
				return __( 'コマ作画', 'mangatica-art-studio' );
			case 'page':
				return __( 'ページ作画', 'mangatica-art-studio' );
			case 'hybrid':
				return __( 'ハイブリッド', 'mangatica-art-studio' );
			case 'cover':
				return __( '表紙', 'mangatica-art-studio' );
			default:
				return __( '未作画', 'mangatica-art-studio' );
		}
	}
}
