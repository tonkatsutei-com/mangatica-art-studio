<?php
/**
 * Art Studio ライセンス設定画面のテンプレート。
 *
 * 実行コード（AdminPage）がエスケープ済みの値を渡す。静的ラベルはこのファイルで gettext 化する。
 *
 * @package Mangatica\ArtStudio
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- 動的な値は AdminPage がエスケープ済み。
?>
<div class="wrap mangatica-art-studio">
	<h1><?php echo $model['page_title']; ?></h1>
	<p class="mangatica-art-studio__desc"><?php echo $model['page_desc']; ?></p>

	<?php if ( '' !== $model['notice'] ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php echo $model['notice']; ?></p></div>
	<?php endif; ?>

	<nav class="mangatica-art-studio__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Art Studio のセクション', 'mangatica-art-studio' ); ?>">
		<?php foreach ( $model['tabs'] as $tab ) : ?>
			<a class="mangatica-art-studio__tab<?php echo $tab['active'] ? ' is-active' : ''; ?>" id="mangatica-tab-<?php echo esc_attr( $tab['key'] ); ?>" href="#mangatica-panel-<?php echo esc_attr( $tab['key'] ); ?>" role="tab" aria-controls="mangatica-panel-<?php echo esc_attr( $tab['key'] ); ?>" aria-selected="<?php echo $tab['active'] ? 'true' : 'false'; ?>" data-mangatica-tab="<?php echo esc_attr( $tab['key'] ); ?>"><?php echo $tab['label']; ?></a>
		<?php endforeach; ?>
	</nav>
	<div class="mangatica-art-studio__panels" data-mangatica-tabpanels>
		<div class="mangatica-art-studio__panel" id="mangatica-panel-license" role="tabpanel" aria-labelledby="mangatica-tab-license" data-mangatica-tabpanel="license">

	<h2><?php esc_html_e( 'ライセンスの状態', 'mangatica-art-studio' ); ?></h2>
	<table class="widefat striped mangatica-art-studio__table">
		<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( '状態', 'mangatica-art-studio' ); ?></th>
				<td><strong data-state="<?php echo $model['state']; ?>"><?php echo $model['state_label']; ?></strong></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'ライセンスキー', 'mangatica-art-studio' ); ?></th>
				<td>
					<?php
					if ( $model['has_license'] ) {
						echo $model['license'];
					} else {
						esc_html_e( '未設定', 'mangatica-art-studio' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( '製品', 'mangatica-art-studio' ); ?></th>
				<td><?php echo $model['product']; ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( '有効期限', 'mangatica-art-studio' ); ?></th>
				<td><?php echo $model['expires_at']; ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( '最終確認（有効）', 'mangatica-art-studio' ); ?></th>
				<td><?php echo $model['verified_at']; ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( '最終試行', 'mangatica-art-studio' ); ?></th>
				<td><?php echo $model['attempted_at']; ?></td>
			</tr>
			<?php if ( $model['has_error'] ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( '最終エラー', 'mangatica-art-studio' ); ?></th>
					<td><code><?php echo $model['last_error']; ?></code></td>
				</tr>
			<?php endif; ?>
		</tbody>
	</table>

	<h2><?php esc_html_e( 'ライセンスキーの設定', 'mangatica-art-studio' ); ?></h2>
	<form method="post" action="<?php echo $model['form_action']; ?>">
		<input type="hidden" name="action" value="<?php echo $model['action_save']; ?>" />
		<input type="hidden" name="_wpnonce" value="<?php echo $model['nonce_save']; ?>" />
		<p>
			<label for="mangatica-license-key"><?php esc_html_e( 'ライセンスキー', 'mangatica-art-studio' ); ?></label><br />
			<input type="password" id="mangatica-license-key" name="<?php echo $model['field_name']; ?>" class="regular-text" autocomplete="off" />
		</p>
		<p class="description"><?php esc_html_e( '空にして保存するとライセンスキーを削除します。ライセンスキーは販売サイトの契約情報に記載されています。', 'mangatica-art-studio' ); ?></p>
		<?php submit_button( __( '保存して検証', 'mangatica-art-studio' ) ); ?>
	</form>

	<h2><?php esc_html_e( '再検証', 'mangatica-art-studio' ); ?></h2>
	<p class="description"><?php esc_html_e( '通常は自動で再検証されます（成功後 1 日 1 回・失敗後 1 時間 1 回）。再契約や更新の直後に確認する場合に使います。', 'mangatica-art-studio' ); ?></p>
	<form method="post" action="<?php echo $model['form_action']; ?>">
		<input type="hidden" name="action" value="<?php echo $model['action_refresh']; ?>" />
		<input type="hidden" name="_wpnonce" value="<?php echo $model['nonce_refresh']; ?>" />
		<?php submit_button( __( '今すぐ再検証', 'mangatica-art-studio' ), 'secondary' ); ?>
	</form>
		</div>

		<div class="mangatica-art-studio__panel" id="mangatica-panel-settings" role="tabpanel" aria-labelledby="mangatica-tab-settings" data-mangatica-tabpanel="settings">

	<h2><?php esc_html_e( '文字合成の設定', 'mangatica-art-studio' ); ?></h2>
	<p class="description"><?php esc_html_e( 'ページ合成時に、吹き出しとセリフの文字を画像へ描画します。同梱の やさしさアンチック（IPA Font License v1.0）を使用します。フォントを個別に指定した場合はそちらを優先します。', 'mangatica-art-studio' ); ?></p>
	<table class="widefat striped mangatica-art-studio__table">
		<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( '使用するフォント', 'mangatica-art-studio' ); ?></th>
				<td><?php echo $model['font_source']; ?></td>
			</tr>
		</tbody>
	</table>
	<form method="post" action="<?php echo $model['form_action']; ?>">
		<input type="hidden" name="action" value="<?php echo $model['settings_action']; ?>" />
		<input type="hidden" name="_wpnonce" value="<?php echo $model['settings_nonce']; ?>" />
		<p>
			<label for="mangatica-lettering-enabled">
				<input type="checkbox" id="mangatica-lettering-enabled" name="<?php echo $model['lettering_field']; ?>" value="1"<?php echo $model['lettering_checked']; ?> />
				<?php esc_html_e( '画像に吹き出しと文字を合成する', 'mangatica-art-studio' ); ?>
			</label>
		</p>
		<p class="description"><?php esc_html_e( 'オフにすると、画像には文字を描かず、セリフは投稿本文に残ります。', 'mangatica-art-studio' ); ?></p>
		<?php submit_button( __( '設定を保存', 'mangatica-art-studio' ) ); ?>
	</form>
		</div>

		<div class="mangatica-art-studio__panel" id="mangatica-panel-assets" role="tabpanel" aria-labelledby="mangatica-tab-assets" data-mangatica-tabpanel="assets">

	<h2><?php esc_html_e( 'Character Sheet の編集', 'mangatica-art-studio' ); ?></h2>
	<p class="description"><?php esc_html_e( '人物の表情・衣装・三面図・禁止事項を編集します。値は作画プロンプトに反映されます（複数項目は読点・カンマ・改行で区切ります）。', 'mangatica-art-studio' ); ?></p>
	<?php if ( ! $model['can_edit_sheet'] ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Character Sheet を編集する権限がありません（edit_mangatica_work）。', 'mangatica-art-studio' ); ?></p></div>
	<?php elseif ( ! $model['has_sheets'] ) : ?>
		<p><?php esc_html_e( '編集できる人物がありません。先に Core で人物を登録してください。', 'mangatica-art-studio' ); ?></p>
	<?php else : ?>
		<table class="widefat striped mangatica-art-studio__table mangatica-art-studio__sheets">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( '人物', 'mangatica-art-studio' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Character Sheet', 'mangatica-art-studio' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $model['sheets'] as $sheet ) : ?>
					<tr>
						<td>
							<strong><?php echo $sheet['name']; ?></strong><br />
							<span class="description"><?php echo $sheet['work_name']; ?></span>
						</td>
						<td>
							<form method="post" action="<?php echo $model['form_action']; ?>">
								<input type="hidden" name="action" value="<?php echo $model['sheet_action']; ?>" />
								<input type="hidden" name="_wpnonce" value="<?php echo $model['sheet_nonce']; ?>" />
								<input type="hidden" name="mangatica_character_id" value="<?php echo esc_attr( (string) $sheet['id'] ); ?>" />
								<div class="mangatica-art-studio__sheet-field">
									<label for="mangatica-sheet-expressions-<?php echo esc_attr( (string) $sheet['id'] ); ?>"><?php esc_html_e( '表情', 'mangatica-art-studio' ); ?></label>
									<input type="text" id="mangatica-sheet-expressions-<?php echo esc_attr( (string) $sheet['id'] ); ?>" name="mangatica_sheet_expressions" class="regular-text" value="<?php echo $sheet['expressions']; ?>" />
								</div>
								<div class="mangatica-art-studio__sheet-field">
									<label for="mangatica-sheet-costumes-<?php echo esc_attr( (string) $sheet['id'] ); ?>"><?php esc_html_e( '衣装', 'mangatica-art-studio' ); ?></label>
									<input type="text" id="mangatica-sheet-costumes-<?php echo esc_attr( (string) $sheet['id'] ); ?>" name="mangatica_sheet_costumes" class="regular-text" value="<?php echo $sheet['costumes']; ?>" />
								</div>
								<div class="mangatica-art-studio__sheet-field">
									<label for="mangatica-sheet-turnaround-<?php echo esc_attr( (string) $sheet['id'] ); ?>"><?php esc_html_e( '三面図・設定', 'mangatica-art-studio' ); ?></label>
									<input type="text" id="mangatica-sheet-turnaround-<?php echo esc_attr( (string) $sheet['id'] ); ?>" name="mangatica_sheet_turnaround" class="regular-text" value="<?php echo $sheet['turnaround']; ?>" />
								</div>
								<div class="mangatica-art-studio__sheet-field">
									<label for="mangatica-sheet-forbidden-<?php echo esc_attr( (string) $sheet['id'] ); ?>"><?php esc_html_e( '禁止事項', 'mangatica-art-studio' ); ?></label>
									<input type="text" id="mangatica-sheet-forbidden-<?php echo esc_attr( (string) $sheet['id'] ); ?>" name="mangatica_sheet_forbidden" class="regular-text" value="<?php echo $sheet['forbidden']; ?>" />
								</div>
								<div class="mangatica-art-studio__sheet-field">
									<label for="mangatica-sheet-notes-<?php echo esc_attr( (string) $sheet['id'] ); ?>"><?php esc_html_e( 'メモ', 'mangatica-art-studio' ); ?></label>
									<textarea id="mangatica-sheet-notes-<?php echo esc_attr( (string) $sheet['id'] ); ?>" name="mangatica_sheet_notes" rows="2" class="large-text"><?php echo $sheet['notes']; ?></textarea>
								</div>
								<button type="submit" class="button button-secondary"><?php esc_html_e( '保存', 'mangatica-art-studio' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Asset Library（素材の一覧・再利用）', 'mangatica-art-studio' ); ?></h2>
	<p class="description"><?php esc_html_e( '作品の素材（基準画像・コマ作画・ページ・表紙）を新しい順に一覧します。ファイル付きの既存素材は、同じ作品の人物の基準画像（character_reference）として再利用できます（ファイルは複製せず、同じ画像を参照します）。', 'mangatica-art-studio' ); ?></p>
	<?php if ( ! $model['can_manage_assets'] ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Asset Library を表示する権限がありません（edit_mangatica_work）。', 'mangatica-art-studio' ); ?></p></div>
	<?php elseif ( ! $model['has_asset_works'] ) : ?>
		<p><?php esc_html_e( '作品がありません。先に Core で作品を登録してください。', 'mangatica-art-studio' ); ?></p>
	<?php else : ?>
		<?php foreach ( $model['asset_works'] as $asset_work ) : ?>
			<table class="widefat striped mangatica-art-studio__table mangatica-art-studio__assets">
				<caption>
					<strong><?php echo $asset_work['name']; ?></strong>
					— <?php echo $asset_work['summary']; ?>
				</caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'ID', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '種別', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '名前', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '人物', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '状態', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '作成日時（UTC）', 'mangatica-art-studio' ); ?></th>
						<th scope="col"><?php esc_html_e( '再利用', 'mangatica-art-studio' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $asset_work['has_assets'] ) : ?>
						<tr><td colspan="7"><?php esc_html_e( '素材がありません。', 'mangatica-art-studio' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $asset_work['assets'] as $asset ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $asset['id'] ); ?></td>
								<td><?php echo $asset['type_label']; ?></td>
								<td><?php echo $asset['name']; ?></td>
								<td><?php echo $asset['character_name']; ?></td>
								<td>
									<?php echo $asset['visibility']; ?>
									<?php echo $asset['has_file'] ? esc_html__( 'ファイルあり', 'mangatica-art-studio' ) : esc_html__( 'ファイルなし', 'mangatica-art-studio' ); ?>
									<?php if ( '' !== $asset['size'] ) : ?>
										（<?php echo $asset['size']; ?>）
									<?php endif; ?>
								</td>
								<td><?php echo $asset['created_at']; ?></td>
								<td>
									<?php if ( $asset['has_file'] && $asset_work['can_reuse'] ) : ?>
										<form method="post" action="<?php echo $model['form_action']; ?>">
											<input type="hidden" name="action" value="<?php echo $model['asset_action']; ?>" />
											<input type="hidden" name="_wpnonce" value="<?php echo $model['asset_nonce']; ?>" />
											<input type="hidden" name="mangatica_work_id" value="<?php echo esc_attr( (string) $asset_work['id'] ); ?>" />
											<input type="hidden" name="mangatica_asset_id" value="<?php echo esc_attr( (string) $asset['id'] ); ?>" />
											<label class="screen-reader-text" for="mangatica-asset-character-<?php echo esc_attr( (string) $asset['id'] ); ?>"><?php esc_html_e( '基準画像にする人物', 'mangatica-art-studio' ); ?></label>
											<select id="mangatica-asset-character-<?php echo esc_attr( (string) $asset['id'] ); ?>" name="mangatica_character_id">
												<?php foreach ( $asset_work['characters'] as $character ) : ?>
													<option value="<?php echo esc_attr( (string) $character['id'] ); ?>"><?php echo $character['name']; ?></option>
												<?php endforeach; ?>
											</select>
											<button type="submit" class="button button-secondary"><?php esc_html_e( '基準画像として再利用', 'mangatica-art-studio' ); ?></button>
										</form>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		<?php endforeach; ?>
	<?php endif; ?>
		</div>

		<div class="mangatica-art-studio__panel" id="mangatica-panel-render" role="tabpanel" aria-labelledby="mangatica-tab-render" data-mangatica-tabpanel="render">

	<h2><?php esc_html_e( '作画の実行', 'mangatica-art-studio' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'エピソードのネーム（コマ構成・セリフ）から Art Studio で作画します。AI と予算を使用し、ジョブはキューに登録されて Cron で実行されます（ページ合成と文字合成は AI を使いません）。', 'mangatica-art-studio' ); ?>
	</p>
	<p class="description">
		<?php esc_html_e( '合成済みのページは、画像の出力（ZIP／個別）と標準投稿（下書き既定・公開は明示時のみ）に使えます。投稿は Core の自動投稿とは別に Art Studio の投稿として作成されます。', 'mangatica-art-studio' ); ?>
	</p>
	<p class="description">
		<?php esc_html_e( '作画では登場人物の基準画像（参照画像）を AI に渡します。ページの作画・合成の後には AI 品質評価（artstudio.evaluate）を自動で実行し、結果をエピソードごとに表示します（AI 品質評価が無効な場合は実行しません）。', 'mangatica-art-studio' ); ?>
	</p>
	<?php if ( ! $model['can_render'] ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( '作画を実行する権限がありません（generate_mangatica_episodes）。', 'mangatica-art-studio' ); ?></p></div>
	<?php elseif ( ! $model['has_episodes'] ) : ?>
		<p><?php esc_html_e( '作画できるエピソードがありません。先に Core でネームを生成してください。', 'mangatica-art-studio' ); ?></p>
	<?php else : ?>
		<?php $paging = $model['episode_paging']; ?>
		<nav class="mangatica-art-studio__paging" aria-label="<?php esc_attr_e( 'エピソード一覧のページ', 'mangatica-art-studio' ); ?>">
			<?php if ( $paging['has_prev'] ) : ?>
				<a class="button button-secondary" href="<?php echo $paging['prev_url']; ?>"><?php esc_html_e( '前へ', 'mangatica-art-studio' ); ?></a>
			<?php else : ?>
				<button type="button" class="button button-secondary" disabled="disabled"><?php esc_html_e( '前へ', 'mangatica-art-studio' ); ?></button>
			<?php endif; ?>
			<span class="mangatica-art-studio__paging-label"><?php echo $paging['range_label']; ?>（<?php echo $paging['page_label']; ?>）</span>
			<?php if ( $paging['has_next'] ) : ?>
				<a class="button button-secondary" href="<?php echo $paging['next_url']; ?>"><?php esc_html_e( '次へ', 'mangatica-art-studio' ); ?></a>
			<?php else : ?>
				<button type="button" class="button button-secondary" disabled="disabled"><?php esc_html_e( '次へ', 'mangatica-art-studio' ); ?></button>
			<?php endif; ?>
		</nav>
		<table class="widefat striped mangatica-art-studio__table mangatica-art-studio__render">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'エピソード', 'mangatica-art-studio' ); ?></th>
					<th scope="col"><?php esc_html_e( '作画状況', 'mangatica-art-studio' ); ?></th>
					<th scope="col"><?php esc_html_e( '作画の登録', 'mangatica-art-studio' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $model['render_episodes'] as $item ) : ?>
					<tr>
						<td>
							<strong><?php echo $item['title']; ?></strong><br />
							<code><?php echo $item['status']; ?></code>
							<?php if ( $item['can_edit'] && '' !== $item['edit_url'] ) : ?>
								<br /><a href="<?php echo $item['edit_url']; ?>"><?php esc_html_e( 'レイアウトを編集', 'mangatica-art-studio' ); ?></a>
							<?php endif; ?>
						</td>
						<td>
							<?php echo $item['summary']; ?><br />
							<span class="mangatica-art-studio__evaluation"><?php echo $item['evaluation_label']; ?></span>
						</td>
						<td>
							<form method="post" action="<?php echo $model['form_action']; ?>">
								<input type="hidden" name="action" value="<?php echo $model['render_action']; ?>" />
								<input type="hidden" name="_wpnonce" value="<?php echo $model['render_nonce']; ?>" />
								<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
								<label for="mangatica-mode-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( 'モード', 'mangatica-art-studio' ); ?></label>
								<select id="mangatica-mode-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_mode">
									<?php foreach ( $model['mode_options'] as $option ) : ?>
										<option value="<?php echo $option['value']; ?>"><?php echo $option['label']; ?></option>
									<?php endforeach; ?>
								</select>
								<label for="mangatica-layout-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( 'レイアウト', 'mangatica-art-studio' ); ?></label>
								<select id="mangatica-layout-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_layout">
									<?php foreach ( $model['layout_options'] as $option ) : ?>
										<option value="<?php echo $option['value']; ?>"><?php echo $option['label']; ?></option>
									<?php endforeach; ?>
								</select>
								<br />
								<label for="mangatica-page-size-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( 'ページサイズ', 'mangatica-art-studio' ); ?></label>
								<select id="mangatica-page-size-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_page_size">
									<?php foreach ( $model['page_size_options'] as $option ) : ?>
										<option value="<?php echo $option['value']; ?>"><?php echo $option['label']; ?></option>
									<?php endforeach; ?>
								</select>
								<label for="mangatica-rows-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( '行ごとのコマ数（自由レイアウト時・空欄ならコマ数に合わせて自動・例: 2,2）', 'mangatica-art-studio' ); ?></label>
								<input type="text" id="mangatica-rows-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_rows" class="small-text" value="" />
								<label for="mangatica-panel-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( '対象コマ番号（コマ作画の部分再生成）', 'mangatica-art-studio' ); ?></label>
								<input type="number" id="mangatica-panel-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_panel_no" class="small-text" min="1" max="12" value="" />
								<label><input type="checkbox" name="mangatica_regenerate" value="1" /><?php esc_html_e( '再生成（作画済みも作り直す）', 'mangatica-art-studio' ); ?></label>
								<button type="submit" class="button button-secondary"><?php esc_html_e( 'キューに登録', 'mangatica-art-studio' ); ?></button>
								<?php if ( ! empty( $item['panel_numbers'] ) ) : ?>
									<span class="mangatica-art-studio__panel-quick">
										<span><?php esc_html_e( 'コマの個別再生成:', 'mangatica-art-studio' ); ?></span>
										<?php foreach ( $item['panel_numbers'] as $panelNumber ) : ?>
											<button type="submit" name="mangatica_panel_quick" value="<?php echo esc_attr( $panelNumber ); ?>" class="button button-link"><?php echo esc_html( sprintf( /* translators: %s: panel number. */ __( 'コマ %s', 'mangatica-art-studio' ), $panelNumber ) ); ?></button>
										<?php endforeach; ?>
									</span>
								<?php endif; ?>
							</form>
							<?php if ( $model['can_export'] && $item['has_pages'] ) : ?>
								<form method="post" action="<?php echo $model['form_action']; ?>" class="mangatica-art-studio__export">
									<input type="hidden" name="action" value="<?php echo $model['export_action']; ?>" />
									<input type="hidden" name="_wpnonce" value="<?php echo $model['export_nonce']; ?>" />
									<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
									<span class="mangatica-art-studio__export-label"><?php esc_html_e( '画像の出力:', 'mangatica-art-studio' ); ?></span>
									<button type="submit" name="mangatica_page_no" value="0" class="button button-secondary"><?php esc_html_e( 'ZIP（全ページ）', 'mangatica-art-studio' ); ?></button>
									<span class="mangatica-art-studio__export-pages" data-mangatica-paging data-per-page="10" data-label-prev="<?php esc_attr_e( '前へ', 'mangatica-art-studio' ); ?>" data-label-next="<?php esc_attr_e( '次へ', 'mangatica-art-studio' ); ?>">
										<?php foreach ( $item['pages'] as $page ) : ?>
											<span class="mangatica-art-studio__export-page" data-mangatica-page-item><button type="submit" name="mangatica_page_no" value="<?php echo esc_attr( $page['page_no'] ); ?>" class="button button-link"><?php echo esc_html( $page['label'] ); ?></button></span>
										<?php endforeach; ?>
									</span>
								</form>
							<?php endif; ?>
							<?php if ( $model['can_post'] && $item['has_pages'] ) : ?>
								<form method="post" action="<?php echo $model['form_action']; ?>" class="mangatica-art-studio__post">
									<input type="hidden" name="action" value="<?php echo $model['post_action']; ?>" />
									<input type="hidden" name="_wpnonce" value="<?php echo $model['post_nonce']; ?>" />
									<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
									<span class="mangatica-art-studio__export-label"><?php esc_html_e( '投稿:', 'mangatica-art-studio' ); ?></span>
									<?php if ( $model['can_publish'] ) : ?>
										<label for="mangatica-post-status-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php esc_html_e( '状態', 'mangatica-art-studio' ); ?></label>
										<select id="mangatica-post-status-<?php echo esc_attr( (string) $item['id'] ); ?>" name="mangatica_post_status">
											<option value="draft"><?php esc_html_e( '下書き', 'mangatica-art-studio' ); ?></option>
											<option value="publish"><?php esc_html_e( '公開', 'mangatica-art-studio' ); ?></option>
										</select>
									<?php else : ?>
										<input type="hidden" name="mangatica_post_status" value="draft" />
									<?php endif; ?>
									<button type="submit" class="button button-secondary"><?php echo $item['post_button_label']; ?></button>
									<?php if ( $item['has_post'] && '' !== $item['post_edit_url'] ) : ?>
										<br /><a href="<?php echo $item['post_edit_url']; ?>"><?php esc_html_e( '投稿を編集', 'mangatica-art-studio' ); ?></a> <code><?php echo $item['post_state_label']; ?></code>
									<?php endif; ?>
								</form>
							<?php endif; ?>
							<?php if ( $model['can_render'] && $item['has_pages'] ) : ?>
								<form method="post" action="<?php echo $model['form_action']; ?>" class="mangatica-art-studio__evaluate">
									<input type="hidden" name="action" value="<?php echo $model['evaluate_action']; ?>" />
									<input type="hidden" name="_wpnonce" value="<?php echo $model['evaluate_nonce']; ?>" />
									<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
									<span class="mangatica-art-studio__export-label"><?php esc_html_e( 'AI 品質評価:', 'mangatica-art-studio' ); ?></span>
									<button type="submit" class="button button-secondary"><?php esc_html_e( 'AI 品質評価を実行', 'mangatica-art-studio' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2 id="mangatica-layout-editor"><?php esc_html_e( 'レイアウトの編集（視覚的編集）', 'mangatica-art-studio' ); ?></h2>
	<p class="description"><?php esc_html_e( 'コマの位置・大きさと吹き出しの位置を編集します。キャンバスの枠をドラッグ（右下のつまみで大きさを変更）するか、下の数値（0〜1）を直接入力して「保存して再合成」を押すと、ページを再合成します。', 'mangatica-art-studio' ); ?></p>
	<?php if ( ! $model['can_edit_layout'] ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'レイアウトを編集する権限がありません（edit_mangatica_episodes）。', 'mangatica-art-studio' ); ?></p></div>
	<?php elseif ( ! $model['has_editor'] ) : ?>
		<p><?php esc_html_e( '「作画の実行」のエピソード一覧にある「レイアウトを編集」を選ぶと、ここに編集キャンバスが表示されます。', 'mangatica-art-studio' ); ?></p>
	<?php else : ?>
		<?php $editor = $model['editor']; ?>
		<p><strong><?php echo $editor['episode_title']; ?></strong> ／ <?php echo $editor['layout_label']; ?></p>
		<form method="post" action="<?php echo $model['form_action']; ?>" class="mangatica-art-studio__editor" data-mangatica-editor>
			<input type="hidden" name="action" value="<?php echo $model['editor_action']; ?>" />
			<input type="hidden" name="_wpnonce" value="<?php echo $model['editor_nonce']; ?>" />
			<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $editor['episode_id'] ); ?>" />
			<?php foreach ( $editor['pages'] as $page ) : ?>
				<div class="mangatica-art-studio__editor-page">
					<h3><?php echo esc_html( sprintf( /* translators: 1: page number, 2: page width, 3: page height. */ __( 'ページ %1$d（%2$d×%3$d）', 'mangatica-art-studio' ), (int) $page['page_no'], (int) $page['width'], (int) $page['height'] ) ); ?></h3>
					<div class="mangatica-art-studio__canvas" data-mangatica-canvas data-page="<?php echo esc_attr( (string) $page['page_no'] ); ?>" style="<?php echo $page['aspect_style']; ?>">
						<?php if ( $page['has_image'] ) : ?>
							<img class="mangatica-art-studio__canvas-bg" src="<?php echo $page['preview_url']; ?>" alt="" draggable="false" />
						<?php endif; ?>
						<?php foreach ( $page['panels'] as $panel ) : ?>
							<div class="mangatica-art-studio__box mangatica-art-studio__box--panel<?php echo $panel['overridden'] ? ' is-overridden' : ''; ?>" data-mangatica-box data-kind="panel" data-page="<?php echo esc_attr( (string) $page['page_no'] ); ?>" data-panel="<?php echo esc_attr( (string) $panel['no'] ); ?>" style="<?php echo $panel['style']; ?>">
								<span class="mangatica-art-studio__box-label"><?php echo esc_html( sprintf( /* translators: %s: panel number. */ __( 'コマ %s', 'mangatica-art-studio' ), $panel['no'] ) ); ?></span>
								<button type="button" class="mangatica-art-studio__handle" data-mangatica-handle aria-label="<?php echo esc_attr( sprintf( /* translators: %s: panel number. */ __( 'コマ %s の大きさを変更', 'mangatica-art-studio' ), $panel['no'] ) ); ?>"></button>
								<?php if ( $panel['has_text'] ) : ?>
									<div class="mangatica-art-studio__box mangatica-art-studio__box--bubble<?php echo $panel['bubble_overridden'] ? ' is-overridden' : ''; ?>" data-mangatica-box data-kind="bubble" data-page="<?php echo esc_attr( (string) $page['page_no'] ); ?>" data-panel="<?php echo esc_attr( (string) $panel['no'] ); ?>" style="<?php echo $panel['bubble_style']; ?>">
										<span class="mangatica-art-studio__bubble-text"><?php echo $panel['text']; ?></span>
										<button type="button" class="mangatica-art-studio__handle" data-mangatica-handle aria-label="<?php echo esc_attr( sprintf( /* translators: %s: panel number. */ __( 'コマ %s の吹き出しの大きさを変更', 'mangatica-art-studio' ), $panel['no'] ) ); ?>"></button>
									</div>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<?php foreach ( $page['panels'] as $panel ) : ?>
						<?php
						$fields = array(
							array( 'kind' => 'panel', 'role' => 'x', 'value' => $panel['x'], 'label' => __( '左 (x)', 'mangatica-art-studio' ) ),
							array( 'kind' => 'panel', 'role' => 'y', 'value' => $panel['y'], 'label' => __( '上 (y)', 'mangatica-art-studio' ) ),
							array( 'kind' => 'panel', 'role' => 'w', 'value' => $panel['w'], 'label' => __( '幅 (w)', 'mangatica-art-studio' ) ),
							array( 'kind' => 'panel', 'role' => 'h', 'value' => $panel['h'], 'label' => __( '高さ (h)', 'mangatica-art-studio' ) ),
						);
						if ( $panel['has_text'] ) {
							$fields[] = array( 'kind' => 'bubble', 'role' => 'x', 'value' => $panel['bubble_x'], 'label' => __( '吹き出し 左 (x)', 'mangatica-art-studio' ) );
							$fields[] = array( 'kind' => 'bubble', 'role' => 'y', 'value' => $panel['bubble_y'], 'label' => __( '吹き出し 上 (y)', 'mangatica-art-studio' ) );
							$fields[] = array( 'kind' => 'bubble', 'role' => 'w', 'value' => $panel['bubble_w'], 'label' => __( '吹き出し 幅 (w)', 'mangatica-art-studio' ) );
							$fields[] = array( 'kind' => 'bubble', 'role' => 'h', 'value' => $panel['bubble_h'], 'label' => __( '吹き出し 高さ (h)', 'mangatica-art-studio' ) );
						}
						?>
						<fieldset class="mangatica-art-studio__fields">
							<legend><?php echo esc_html( sprintf( /* translators: %s: panel number. */ __( 'コマ %s', 'mangatica-art-studio' ), $panel['no'] ) ); ?></legend>
							<?php foreach ( $fields as $field ) : ?>
								<?php
								$fieldId   = 'mangatica-' . $field['kind'] . '-' . (int) $page['page_no'] . '-' . (int) $panel['no'] . '-' . $field['role'];
								$fieldName = ( 'panel' === $field['kind'] )
									? 'mangatica_cells[' . (int) $page['page_no'] . '][' . (int) $panel['no'] . '][' . $field['role'] . ']'
									: 'mangatica_bubbles[' . (int) $panel['no'] . '][' . $field['role'] . ']';
								?>
								<span class="mangatica-art-studio__field">
									<label for="<?php echo esc_attr( $fieldId ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
									<input type="number" id="<?php echo esc_attr( $fieldId ); ?>" name="<?php echo esc_attr( $fieldName ); ?>" value="<?php echo $field['value']; ?>" min="0" max="1" step="0.0001" class="small-text" data-mangatica-input data-kind="<?php echo esc_attr( $field['kind'] ); ?>" data-page="<?php echo esc_attr( (string) $page['page_no'] ); ?>" data-panel="<?php echo esc_attr( (string) $panel['no'] ); ?>" data-role="<?php echo esc_attr( $field['role'] ); ?>" />
								</span>
							<?php endforeach; ?>
						</fieldset>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
			<?php submit_button( __( '保存して再合成', 'mangatica-art-studio' ) ); ?>
		</form>
		<form method="post" action="<?php echo $model['form_action']; ?>">
			<input type="hidden" name="action" value="<?php echo $model['editor_reset_action']; ?>" />
			<input type="hidden" name="_wpnonce" value="<?php echo $model['editor_reset_nonce']; ?>" />
			<input type="hidden" name="mangatica_episode_id" value="<?php echo esc_attr( (string) $editor['episode_id'] ); ?>" />
			<input type="hidden" name="mangatica_page_no" value="0" />
			<?php submit_button( __( '既定のレイアウトに戻す（このエピソードの上書きを削除）', 'mangatica-art-studio' ), 'secondary' ); ?>
		</form>
	<?php endif; ?>
		</div>
	</div>
</div>
