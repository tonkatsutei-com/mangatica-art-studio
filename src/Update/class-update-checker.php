<?php
/**
 * プラグインの自動更新（plugin-update-checker の配線）。
 *
 * 公開用リポジトリ（配布物のみを置く public リポジトリ）の main ブランチを参照し、
 * WordPress 標準の更新通知・自動更新に載せる（Gachi Review.AI と同じ方式）。
 * 開発用リポジトリ（mangatica-dev）は private のまま。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Update;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 自動更新チェッカー（Plugin Update Checker v5.7 の配線）。
 */
class UpdateChecker {

	/**
	 * 公開用リポジトリ（配布物のみ。private の開発用リポジトリとは別）。
	 *
	 * plugin-update-checker は GitHub のリリース → タグ → ブランチの順に探し、
	 * 見つかった版の zipball（GitHub 公式の Download ZIP）をダウンロードする。
	 */
	public const REPOSITORY_URL = 'https://github.com/tonkatsutei-com/mangatica-art-studio';

	/**
	 * 更新対象のプラグイン slug（プラグインフォルダ名）。
	 */
	public const SLUG = 'mangatica-art-studio';

	/**
	 * 更新チェックの間隔（時間）。PUC の既定と同じ 12 時間。
	 */
	public const CHECK_PERIOD = 12;

	/**
	 * 既定ブランチ（公開リポジトリの main。リリース・タグがあればそちらが優先される）。
	 */
	public const BRANCH = 'main';

	/**
	 * 登録済みフラグ（同一リクエスト内の二重登録を防ぐ。PUC は slug の重複を拒否する）。
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * 更新チェッカーを登録する。
	 *
	 * `plugins_loaded` から呼ぶ。定数 `MANGATICA_ART_STUDIO_AUTO_UPDATE` を false で定義した
	 * 環境（SFTP でデプロイする開発機など）では何もしない。
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		if ( defined( 'MANGATICA_ART_STUDIO_AUTO_UPDATE' ) && ! MANGATICA_ART_STUDIO_AUTO_UPDATE ) {
			return;
		}

		$loader = MANGATICA_ART_STUDIO_PLUGIN_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';

		if ( ! is_readable( $loader ) ) {
			// 同梱物が無い（旧版の配布物など）ときは、更新チェックを黙って諦める
			// （管理画面を壊さない）。
			return;
		}

		require_once $loader;

		if ( ! class_exists( '\\YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory' ) ) {
			return;
		}

		$checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
			self::REPOSITORY_URL,
			MANGATICA_ART_STUDIO_PLUGIN_FILE,
			self::SLUG,
			self::CHECK_PERIOD
		);

		// リリース・タグが無い場合のフォールバック（公開用リポジトリの既定ブランチ）。
		if ( method_exists( $checker, 'setBranch' ) ) {
			$checker->setBranch( self::BRANCH );
		}

		self::$registered = true;
	}
}
