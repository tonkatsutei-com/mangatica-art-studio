<?php
/**
 * 機能可否の窓口（ライセンス判定・Art Studio 用ラッパー）。
 *
 * 実体は共通ライブラリ `shared/src/License`（Mangatica\Shared\License\Capabilities）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

use Mangatica\Shared\License\Capabilities as SharedCapabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Art Studio の機能可否の唯一の窓口（PLAN §14）。
 *
 * - 許可の条件: 応答の product が自製品と一致 AND 現在日 <= expires_at（猶予なし）。
 * - 再検証は成功後 1 日 1 回・失敗後 1 時間 1 回まで。
 * - 通信障害時は最後に成功した検証情報を継承する（既知の期限は延長しない＝判定は現在日で行う）。
 * - 停止時もデータは保持する（停止するのは新規ジョブ・有料工程の実行のみ）。
 */
final class Capabilities {

	/**
	 * 自製品の slug。
	 */
	public const PRODUCT = 'art-studio';

	/**
	 * 契約が有効か。
	 *
	 * @return bool
	 */
	public static function isActive(): bool {
		return SharedCapabilities::isActive( self::PRODUCT );
	}

	/**
	 * 現在の状態コードを返す（必要なら再検証する）。
	 *
	 * @return string Status::STATE_* のいずれか。
	 */
	public static function state(): string {
		return SharedCapabilities::state( self::PRODUCT, 'MANGATICA_ART_STUDIO_VERIFY_URL', 'mangatica_art_studio_verify_url' );
	}

	/**
	 * ライセンスキーを保存して即時に検証する（管理画面）。
	 *
	 * 空文字を渡すとライセンスを削除する。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @return array 更新後の保存データ。
	 */
	public static function setLicense( string $licenseId ): array {
		return SharedCapabilities::setLicense( self::PRODUCT, $licenseId, 'MANGATICA_ART_STUDIO_VERIFY_URL', 'mangatica_art_studio_verify_url' );
	}

	/**
	 * 強制的に再検証する（再検証間隔を無視する）。
	 *
	 * @return array 更新後の保存データ。
	 */
	public static function refresh(): array {
		return SharedCapabilities::refresh( self::PRODUCT, 'MANGATICA_ART_STUDIO_VERIFY_URL', 'mangatica_art_studio_verify_url' );
	}

	/**
	 * 管理画面向けの状態サマリを返す（ライセンスキーはマスクする）。
	 *
	 * @return array
	 */
	public static function summary(): array {
		return SharedCapabilities::summary( self::PRODUCT );
	}
}
