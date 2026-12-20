<?php
/**
 * Art Studio の作画プロンプト構築。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Character\CharacterSheet;
use Mangatica\ArtStudio\Layout\PageLayout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * コマ単位・ページ単位の作画プロンプトを決定的に組み立てる。
 *
 * Core と同じく画像内に文字・吹き出しを描かせない（セリフは Lettering で独立管理し、
 * フォントが設定されている場合は合成時に描画する）。Character Sheet の表情・衣装・三面図を反映する。
 */
final class PromptBuilder {

	/**
	 * コマ作画のプロンプトを構築する。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @param array $panel    コマ（no / composition / dialogue / characters）。
	 * @param array $page     所属ページ（page_no / layout / reading）。
	 * @param array $sheets   Character Sheet（名前キー）。
	 * @param array $options  オプション（language 等）。
	 * @return string
	 */
	public static function panel( array $snapshot, array $panel, array $page, array $sheets = array(), array $options = array() ): string {
		$title   = isset( $snapshot['work_name'] ) ? (string) $snapshot['work_name'] : '';
		$style   = isset( $snapshot['style_bible'] ) && is_array( $snapshot['style_bible'] ) ? $snapshot['style_bible'] : array();
		$story   = isset( $snapshot['story_bible'] ) && is_array( $snapshot['story_bible'] ) ? $snapshot['story_bible'] : array();
		$art     = isset( $style['art_style'] ) && '' !== (string) $style['art_style'] ? (string) $style['art_style'] : 'モノクロの日本マンガ、白黒線画、スクリーントーン';
		$setting = isset( $story['setting'] ) ? (string) $story['setting'] : '';
		$pageNo  = isset( $page['page_no'] ) ? (int) $page['page_no'] : 1;
		$no      = isset( $panel['no'] ) ? (int) $panel['no'] : 1;
		$layout  = isset( $page['layout'] ) ? (string) $page['layout'] : PageLayout::LAYOUT_4KOMA;
		$reading = isset( $page['reading'] ) ? (string) $page['reading'] : PageLayout::READING_RTL;

		$lines   = array();
		$lines[] = sprintf(
			'モノクロの日本マンガの1コマ（第%dページ・コマ%d、レイアウト: %s、読み順: %s）。白黒の線画、スクリーントーン、余白あり。',
			$pageNo,
			$no,
			PageLayout::layoutLabel( $layout ),
			PageLayout::readingLabel( $reading )
		);
		$lines[] = '文字・吹き出し・セリフ・効果音・記号は一切描かないでください（セリフは別途、投稿本文に合成します）。';
		$lines[] = '単一のコマだけを描いてください。コマ枠・枠線・コマ割り・分割線・パネル境界は一切描かないでください。余白いっぱいに 1 つの構図だけを描いてください。';
		$lines[] = '既存の第三者の著作物を複製せず、オリジナルの表現にしてください。';
		$lines[] = '作品: ' . $title;
		$lines[] = '画風: ' . $art;
		if ( '' !== $setting ) {
			$lines[] = '世界観: ' . mb_substr( $setting, 0, 400 );
		}

		$composition = isset( $panel['composition'] ) ? trim( (string) $panel['composition'] ) : '';
		if ( '' !== $composition ) {
			$lines[] = 'コマの構図: ' . $composition;
		}
		$dialogue = isset( $panel['dialogue'] ) ? trim( (string) $panel['dialogue'] ) : '';
		if ( '' !== $dialogue ) {
			$lines[] = '場面のセリフ（画像には描かないでください）: ' . mb_substr( $dialogue, 0, 160 );
		}

		$names = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
		$rows  = self::characterLines( $names, $snapshot, $sheets );
		if ( ! empty( $rows ) ) {
			$lines[] = '登場人物:';
			foreach ( $rows as $row ) {
				$lines[] = '- ' . $row;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * ページ一括作画（方式 B）のプロンプトを構築する。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @param array $page     ページ（page_no / layout / reading / panels）。
	 * @param array $panels   全コマ（コマ番号キー）。
	 * @param array $sheets   Character Sheet。
	 * @param array $options  オプション。
	 * @return string
	 */
	public static function page( array $snapshot, array $page, array $panels, array $sheets = array(), array $options = array() ): string {
		$title   = isset( $snapshot['work_name'] ) ? (string) $snapshot['work_name'] : '';
		$style   = isset( $snapshot['style_bible'] ) && is_array( $snapshot['style_bible'] ) ? $snapshot['style_bible'] : array();
		$story   = isset( $snapshot['story_bible'] ) && is_array( $snapshot['story_bible'] ) ? $snapshot['story_bible'] : array();
		$art     = isset( $style['art_style'] ) && '' !== (string) $style['art_style'] ? (string) $style['art_style'] : 'モノクロの日本マンガ、白黒線画、スクリーントーン';
		$setting = isset( $story['setting'] ) ? (string) $story['setting'] : '';
		$pageNo  = isset( $page['page_no'] ) ? (int) $page['page_no'] : 1;
		$layout  = isset( $page['layout'] ) ? (string) $page['layout'] : PageLayout::LAYOUT_4KOMA;
		$reading = isset( $page['reading'] ) ? (string) $page['reading'] : PageLayout::READING_RTL;
		$items   = isset( $page['panel_numbers'] ) && is_array( $page['panel_numbers'] ) ? $page['panel_numbers'] : array();

		$lines   = array();
		$lines[] = sprintf(
			'モノクロの日本マンガの1ページ（第%dページ、%dコマ、レイアウト: %s、読み順: %s）。白黒の線画、スクリーントーン。',
			$pageNo,
			count( $items ),
			PageLayout::layoutLabel( $layout ),
			PageLayout::readingLabel( $reading )
		);
		$lines[] = '文字・吹き出し・セリフ・効果音・記号は一切描かないでください（セリフは別途、投稿本文に合成します）。';
		$lines[] = '既存の第三者の著作物を複製せず、オリジナルの表現にしてください。';
		$lines[] = '指定のコマ数とレイアウトに従ってページを描いてください。各コマの中をさらに分割したり、余分な枠を追加したりしないでください。';
		$lines[] = '作品: ' . $title;
		$lines[] = '画風: ' . $art;
		if ( '' !== $setting ) {
			$lines[] = '世界観: ' . mb_substr( $setting, 0, 400 );
		}

		$allNames = array();
		foreach ( $items as $panelNo ) {
			$panel = isset( $panels[ (int) $panelNo ] ) ? $panels[ (int) $panelNo ] : array();
			$names = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			foreach ( $names as $name ) {
				$name = trim( (string) $name );
				if ( '' !== $name ) {
					$allNames[ $name ] = $name;
				}
			}
		}
		$rows = self::characterLines( array_values( $allNames ), $snapshot, $sheets );
		if ( ! empty( $rows ) ) {
			$lines[] = '登場人物:';
			foreach ( $rows as $row ) {
				$lines[] = '- ' . $row;
			}
		}

		$lines[] = 'コマ構成:';
		foreach ( $items as $index => $panelNo ) {
			$panel       = isset( $panels[ (int) $panelNo ] ) ? $panels[ (int) $panelNo ] : array();
			$composition = isset( $panel['composition'] ) ? trim( (string) $panel['composition'] ) : '';
			$names       = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? implode( '、', array_map( 'strval', $panel['characters'] ) ) : '';
			$line        = sprintf( '%d. %s', (int) $index + 1, $composition );
			if ( '' !== $names ) {
				$line .= '（登場: ' . $names . '）';
			}
			$lines[] = $line;
		}

		return implode( "\n", $lines );
	}

	/**
	 * 表紙（カバー画像）のプロンプトを構築する（EXT-A02）。
	 *
	 * @param array $snapshot 設定スナップショット。
	 * @param array $episode  エピソード行（episode_number / title）。
	 * @param array $panels   全コマ（コマ番号キー）。
	 * @param array $sheets   Character Sheet。
	 * @param array $options  オプション（未使用）。
	 * @return string
	 */
	public static function cover( array $snapshot, array $episode, array $panels = array(), array $sheets = array(), array $options = array() ): string {
		$title   = isset( $snapshot['work_name'] ) ? (string) $snapshot['work_name'] : '';
		$style   = isset( $snapshot['style_bible'] ) && is_array( $snapshot['style_bible'] ) ? $snapshot['style_bible'] : array();
		$story   = isset( $snapshot['story_bible'] ) && is_array( $snapshot['story_bible'] ) ? $snapshot['story_bible'] : array();
		$art     = isset( $style['art_style'] ) && '' !== (string) $style['art_style'] ? (string) $style['art_style'] : 'モノクロの日本マンガ、白黒線画、スクリーントーン';
		$setting = isset( $story['setting'] ) ? (string) $story['setting'] : '';
		$number  = isset( $episode['episode_number'] ) ? (int) $episode['episode_number'] : 0;
		$epTitle = isset( $episode['title'] ) ? trim( (string) $episode['title'] ) : '';

		$lines   = array();
		$lines[] = 'モノクロの日本マンガの表紙（カバー画像）。作品の雰囲気が伝わる構図、白黒の線画、スクリーントーン。';
		$lines[] = '文字・タイトル・吹き出し・セリフ・効果音・記号は一切描かないでください（タイトルは別途、投稿に表示します）。';
		$lines[] = '既存の第三者の著作物を複製せず、オリジナルの表現にしてください。';
		$lines[] = '作品: ' . $title;
		if ( $number > 0 ) {
			$lines[] = '話数: 第' . $number . '話' . ( '' !== $epTitle ? '「' . mb_substr( $epTitle, 0, 80 ) . '」' : '' );
		}
		$lines[] = '画風: ' . $art;
		if ( '' !== $setting ) {
			$lines[] = '世界観: ' . mb_substr( $setting, 0, 400 );
		}

		$names = array();
		foreach ( $panels as $panel ) {
			$chars = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			foreach ( $chars as $name ) {
				$name = trim( (string) $name );
				if ( '' !== $name ) {
					$names[ $name ] = $name;
				}
			}
		}
		$rows = self::characterLines( array_values( $names ), $snapshot, $sheets );
		if ( ! empty( $rows ) ) {
			$lines[] = '登場人物:';
			foreach ( $rows as $row ) {
				$lines[] = '- ' . $row;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * 人物名の配列からプロンプト用の人物説明行を組み立てる（Character Sheet を優先する）。
	 *
	 * @param array $names    人物名。
	 * @param array $snapshot 設定スナップショット。
	 * @param array $sheets   Character Sheet。
	 * @return string[]
	 */
	private static function characterLines( array $names, array $snapshot, array $sheets ): array {
		$snapshotChars = array();
		$characters    = isset( $snapshot['characters'] ) && is_array( $snapshot['characters'] ) ? $snapshot['characters'] : array();
		foreach ( $characters as $character ) {
			$name = isset( $character['name'] ) ? trim( (string) $character['name'] ) : '';
			if ( '' !== $name ) {
				$snapshotChars[ $name ] = $character;
			}
		}
		$rows = array();
		foreach ( $names as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			if ( isset( $sheets[ $name ] ) && is_array( $sheets[ $name ] ) ) {
				$line = CharacterSheet::describe( $sheets[ $name ] );
				if ( '' !== $line ) {
					$rows[] = $line;
					continue;
				}
			}
			if ( isset( $snapshotChars[ $name ] ) ) {
				$character = $snapshotChars[ $name ];
				$role      = isset( $character['role'] ) ? (string) $character['role'] : '';
				$look      = isset( $character['appearance'] ) ? (string) $character['appearance'] : '';
				$rows[]    = $name . ( '' !== $role ? '（' . $role . '）' : '' ) . ( '' !== $look ? ': ' . $look : '' );
				continue;
			}
			$rows[] = $name;
		}
		return $rows;
	}
}
