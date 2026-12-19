<?php
/**
 * Art Studio の初期化・拡張登録。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\System;

use Mangatica\ArtStudio\Admin\AdminPage;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\ArtStudio\Production\CoverRenderer;
use Mangatica\ArtStudio\Production\Evaluation;
use Mangatica\ArtStudio\Production\PageComposer;
use Mangatica\ArtStudio\Production\PageRenderer;
use Mangatica\ArtStudio\Production\PanelRenderer;
use Mangatica\ArtStudio\Production\Pipeline;
use Mangatica\ArtStudio\Update\UpdateChecker;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Extension\ExtensionRegistry;
use Mangatica\Extension\FeatureRegistry;
use Mangatica\Extension\WorkflowRegistry;
use Mangatica\Production\ProductionState;
use Mangatica\Task\Task;
use Mangatica\Task\TaskHandlers;
use Mangatica\Task\TaskRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core の拡張 API（PLAN §12）へ自己登録し、契約制御のフィルタと管理画面を登録する。
 *
 * - 登録: ExtensionRegistry / FeatureRegistry / TaskRegistry / TaskHandlers / WorkflowRegistry。
 * - 契約制御: `mangatica_feature_available`（機能の利用可否）と
 *   `mangatica_job_pre_run`（有料工程・Art Studio 使用エピソードの実行直前の再確認）。
 */
class Bootstrap {

	/**
	 * 拡張 ID。
	 */
	public const EXTENSION_ID = 'mangatica/art-studio';

	/**
	 * 製品 slug（ライセンス API の product）。
	 */
	public const PRODUCT = 'art-studio';

	/**
	 * 提供元 URL（https のみ）。
	 */
	public const PROVIDER_URL = 'https://mangatica.tonkatsutei.com/';

	/**
	 * 必要 Core 版（`mangatica_job_pre_run` フックを提供する 0.13.0 以上）。
	 */
	public const REQUIRES_CORE = '0.13.0';

	/**
	 * 拡張 API 版。
	 */
	public const API_VERSION = 1;

	/**
	 * 提供機能 ID。
	 */
	public const FEATURES = array( 'manga.render.page', 'manga.render.panel', 'manga.lettering.compose' );

	/**
	 * ページ作画の工程タスク ID。
	 */
	public const TASK_PAGE_RENDER = 'artstudio.render.page';

	/**
	 * コマ作画の工程タスク ID。
	 */
	public const TASK_PANEL_RENDER = 'artstudio.render.panel';

	/**
	 * ページ合成の工程タスク ID。
	 */
	public const TASK_PAGE_COMPOSE = 'artstudio.compose.page';

	/**
	 * 表紙（カバー画像）の工程タスク ID。
	 */
	public const TASK_COVER_RENDER = 'artstudio.render.cover';

	/**
	 * AI 品質評価の工程タスク ID。
	 */
	public const TASK_EVALUATE = 'artstudio.evaluate';

	/**
	 * Art Studio のワークフロー ID。
	 */
	public const WORKFLOW_ID    = 'artstudio.page';
	public const WORKFLOW_PANEL = 'artstudio.panel';
	public const WORKFLOW_HYBRID = 'artstudio.hybrid';
	public const WORKFLOW_COVER  = 'artstudio.cover';

	/**
	 * 初期化済みフラグ。
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * 拡張の自己登録（Core の mangatica_register_extensions フック）。
	 *
	 * Core が無い場合は何もしない。登録が拒否された（重複・非互換）場合も
	 * 機能・タスクは登録しない（Core は通常どおり動作を継続する）。
	 *
	 * @return void
	 */
	public static function registerExtension(): void {
		if ( ! class_exists( '\Mangatica\Extension\ExtensionRegistry' ) ) {
			return;
		}
		$result = ExtensionRegistry::register(
			array(
				'id'            => self::EXTENSION_ID,
				'name'          => 'Mangatica Art Studio',
				'version'       => defined( 'MANGATICA_ART_STUDIO_VERSION' ) ? MANGATICA_ART_STUDIO_VERSION : '0.0.0',
				'requires_core' => self::REQUIRES_CORE,
				'api_version'   => self::API_VERSION,
				'features'      => self::FEATURES,
				'provider_url'  => self::PROVIDER_URL,
			)
		);
		if ( true !== $result ) {
			return;
		}

		foreach ( self::FEATURES as $feature ) {
			FeatureRegistry::registerImplementation( $feature, 'art-studio/' . $feature, self::EXTENSION_ID );
		}

		// ページ作画（方式 B・ハイブリッドのベース）。版 2: 骨格から実作画へ。
		TaskRegistry::register( new Task( self::TASK_PAGE_RENDER, 2, 'image.generate', null, '{{artwork_prompt}}', 2 ) );
		TaskHandlers::register( self::TASK_PAGE_RENDER, array( PageRenderer::class, 'render' ) );
		// コマ作画（方式 C・部分再生成）。
		TaskRegistry::register( new Task( self::TASK_PANEL_RENDER, 1, 'image.generate', null, '{{artwork_prompt}}', 1 ) );
		TaskHandlers::register( self::TASK_PANEL_RENDER, array( PanelRenderer::class, 'render' ) );
		// ページ合成（方式 C の仕上げ・方式 D の上書き・文字合成。AI を使わないローカル工程）。
		TaskRegistry::register( new Task( self::TASK_PAGE_COMPOSE, 1, 'local' ) );
		TaskHandlers::register( self::TASK_PAGE_COMPOSE, array( PageComposer::class, 'render' ) );
		// 表紙（カバー画像・EXT-A02）。
		TaskRegistry::register( new Task( self::TASK_COVER_RENDER, 1, 'image.generate', null, '{{artwork_prompt}}', 1 ) );
		TaskHandlers::register( self::TASK_COVER_RENDER, array( CoverRenderer::class, 'render' ) );
		// AI 品質評価（合成済みページの画像分析・EXT-A05）。
		TaskRegistry::register( new Task( self::TASK_EVALUATE, 1, 'image.analyze', Evaluation::schema(), Evaluation::prompt(), 1 ) );
		TaskHandlers::register( self::TASK_EVALUATE, array( Evaluation::class, 'evaluate' ) );

		// ワークフロー（ネーム・脚本は Core 側で作成済みの前提。Art Studio の工程だけを宣言する）。
		WorkflowRegistry::register( self::WORKFLOW_ID, array( self::TASK_PAGE_RENDER ), self::EXTENSION_ID );
		WorkflowRegistry::register(
			self::WORKFLOW_PANEL,
			array(
				self::TASK_PANEL_RENDER => array(),
				self::TASK_PAGE_COMPOSE => array( self::TASK_PANEL_RENDER ),
			),
			self::EXTENSION_ID
		);
		WorkflowRegistry::register(
			self::WORKFLOW_HYBRID,
			array(
				self::TASK_PAGE_RENDER  => array(),
				self::TASK_PANEL_RENDER => array( self::TASK_PAGE_RENDER ),
				self::TASK_PAGE_COMPOSE => array( self::TASK_PAGE_RENDER, self::TASK_PANEL_RENDER ),
			),
			self::EXTENSION_ID
		);
		WorkflowRegistry::register( self::WORKFLOW_COVER, array( self::TASK_COVER_RENDER ), self::EXTENSION_ID );
	}

	/**
	 * フィルタ・管理画面を登録する（plugins_loaded・Core の初期化後）。
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'mangatica_feature_available', array( __CLASS__, 'filterFeatureAvailable' ), 10, 2 );
		add_filter( 'mangatica_job_pre_run', array( __CLASS__, 'filterJobPreRun' ), 10, 3 );
		add_filter( 'mangatica_price_table', array( __CLASS__, 'filterPriceTable' ) );
		// コマ再生成に伴うページ合成の自動登録（Core の Workflow は拡張工程を連鎖させないため Art Studio 側で行う）。
		add_action( 'mangatica_job_succeeded', array( Pipeline::class, 'onJobSucceeded' ), 10, 3 );
		add_action( 'init', array( __CLASS__, 'loadTextdomain' ) );
		AdminPage::registerHooks();
		// WordPress 標準の更新 UI との連携（公開用 GitHub リポジトリを plugin-update-checker で参照）。
		UpdateChecker::register();
	}

	/**
	 * 概算価格表へ Art Studio の画像生成タスクを追加する（`mangatica_price_table`）。
	 *
	 * Core の PriceTable は未知タスクを 0 円で扱うため、有料工程の概算をここで与える。
	 * 金額は概算であり、実請求と一致する保証はない。
	 *
	 * @param mixed $table 価格表。
	 * @return array
	 */
	public static function filterPriceTable( $table ): array {
		if ( ! is_array( $table ) ) {
			$table = array();
		}
		if ( ! isset( $table[ self::TASK_PAGE_RENDER ] ) ) {
			$table[ self::TASK_PAGE_RENDER ] = 0.04;
		}
		if ( ! isset( $table[ self::TASK_PANEL_RENDER ] ) ) {
			$table[ self::TASK_PANEL_RENDER ] = 0.04;
		}
		if ( ! isset( $table[ self::TASK_COVER_RENDER ] ) ) {
			$table[ self::TASK_COVER_RENDER ] = 0.04;
		}
		if ( ! isset( $table[ self::TASK_EVALUATE ] ) ) {
			$table[ self::TASK_EVALUATE ] = 0.005;
		}
		return $table;
	}

	/**
	 * 機能の利用可否フィルタ（`mangatica_feature_available`）。
	 *
	 * Art Studio の機能 ID について、実装が登録されていて、かつ契約が有効な場合にのみ利用可とする。
	 *
	 * @param bool   $available 実装が 1 件以上あるか（Core の既定値）。
	 * @param string $feature   機能 ID。
	 * @return bool
	 */
	public static function filterFeatureAvailable( $available, $feature = '' ): bool {
		if ( ! in_array( (string) $feature, self::FEATURES, true ) ) {
			return (bool) $available;
		}
		if ( ! $available ) {
			return false;
		}
		return Capabilities::isActive();
	}

	/**
	 * ジョブ実行直前の契約確認フィルタ（`mangatica_job_pre_run`・PLAN §11 / §14）。
	 *
	 * Art Studio の工程、または Art Studio を使用したエピソードのジョブは、
	 * 実行直前に契約を再確認する。無効なら `capability_denied` を返して実行させない
	 * （既存のデータ・成果物は保持される）。
	 *
	 * @param true|\WP_Error $allowed 実行の可否。
	 * @param array          $job     ジョブ行。
	 * @param array          $input   入力データ（未使用）。
	 * @return true|\WP_Error
	 */
	public static function filterJobPreRun( $allowed, $job = array(), $input = array() ) {
		if ( is_wp_error( $allowed ) || false === $allowed ) {
			return $allowed;
		}
		if ( ! is_array( $job ) ) {
			return $allowed;
		}
		$taskId    = isset( $job['job_type'] ) ? (string) $job['job_type'] : '';
		$episodeId = isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0;
		$isArtTask = 0 === strpos( $taskId, 'artstudio.' );
		$usesArt   = $episodeId > 0 && self::episodeUsesArtStudio( $episodeId );
		if ( ! $isArtTask && ! $usesArt ) {
			return $allowed;
		}
		if ( Capabilities::isActive() ) {
			return $allowed;
		}
		return new \WP_Error(
			'capability_denied',
			'Art Studio のライセンスが有効ではありません（期限切れまたは未認証）。既存のデータは保持されます。'
		);
	}

	/**
	 * エピソードが Art Studio を使用しているか（production_data の `artstudio.used`）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return bool
	 */
	public static function episodeUsesArtStudio( int $episodeId ): bool {
		if ( ! class_exists( '\Mangatica\Episode\EpisodeRepository' ) || ! class_exists( '\Mangatica\Production\ProductionState' ) ) {
			return false;
		}
		$episode = EpisodeRepository::get( $episodeId );
		if ( ! $episode ) {
			return false;
		}
		$state = ProductionState::get( $episode );
		return ! empty( $state['artstudio']['used'] );
	}

	/**
	 * 翻訳ファイルを読み込む（テキストドメインはプラグイン slug と一致させる）。
	 *
	 * @return void
	 */
	public static function loadTextdomain(): void {
		if ( ! defined( 'MANGATICA_ART_STUDIO_PLUGIN_FILE' ) ) {
			return;
		}
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- 同梱の .mo を読み込むために必要。
		load_plugin_textdomain(
			'mangatica-art-studio',
			false,
			dirname( plugin_basename( MANGATICA_ART_STUDIO_PLUGIN_FILE ) ) . '/languages'
		);
	}
}
