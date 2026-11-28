/* FW 活動資訊區塊：編輯器端。不需要建置步驟，直接使用 WordPress 內建的 wp.* 套件。 */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { createElement: el, Fragment } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, TextControl, TextareaControl } = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const { __ } = wp.i18n;

	function preview( name, attributes, emptyText ) {
		return el( ServerSideRender, {
			block: name,
			attributes,
			EmptyResponsePlaceholder: () => el( 'p', { className: 'fw-evb-empty' }, emptyText ),
		} );
	}

	registerBlockType( 'fw/schedule', {
		apiVersion: 3,
		title: __( '活動時刻表', 'fw-event-blocks' ),
		description: __( '每行一筆：時間|節目|地點（地點可省略）。', 'fw-event-blocks' ),
		category: 'widgets',
		icon: 'clock',
		attributes: { title: { type: 'string', default: '' }, rows: { type: 'string', default: '' } },
		edit( { attributes, setAttributes } ) {
			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( '時刻表內容', 'fw-event-blocks' ) },
						el( TextControl, { label: __( '表格標題', 'fw-event-blocks' ), value: attributes.title, onChange: ( v ) => setAttributes( { title: v } ) } ),
						el( TextareaControl, {
							label: __( '時刻表（每行：時間|節目|地點）', 'fw-event-blocks' ),
							help: __( '例：18:00|開幕表演|主舞台', 'fw-event-blocks' ),
							rows: 10,
							value: attributes.rows,
							onChange: ( v ) => setAttributes( { rows: v } ),
						} )
					)
				),
				el( 'div', useBlockProps(), preview( 'fw/schedule', attributes, __( '在右側欄位輸入時刻表。', 'fw-event-blocks' ) ) )
			);
		},
		save: () => null,
	} );

	registerBlockType( 'fw/info-card', {
		apiVersion: 3,
		title: __( '活動資訊卡片', 'fw-event-blocks' ),
		category: 'widgets',
		icon: 'id',
		attributes: {
			heading: { type: 'string', default: '' },
			body: { type: 'string', default: '' },
			linkUrl: { type: 'string', default: '' },
			linkText: { type: 'string', default: '' },
		},
		edit( { attributes, setAttributes } ) {
			const set = ( key ) => ( v ) => setAttributes( { [ key ]: v } );
			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( '卡片內容', 'fw-event-blocks' ) },
						el( TextControl, { label: __( '標題', 'fw-event-blocks' ), value: attributes.heading, onChange: set( 'heading' ) } ),
						el( TextareaControl, { label: __( '內文', 'fw-event-blocks' ), rows: 6, value: attributes.body, onChange: set( 'body' ) } ),
						el( TextControl, { label: __( '連結網址（選填）', 'fw-event-blocks' ), type: 'url', value: attributes.linkUrl, onChange: set( 'linkUrl' ) } ),
						el( TextControl, { label: __( '連結文字（選填）', 'fw-event-blocks' ), value: attributes.linkText, onChange: set( 'linkText' ) } )
					)
				),
				el( 'div', useBlockProps(), preview( 'fw/info-card', attributes, __( '在右側欄位輸入卡片內容。', 'fw-event-blocks' ) ) )
			);
		},
		save: () => null,
	} );

	registerBlockType( 'fw/map', {
		apiVersion: 3,
		title: __( '活動地圖', 'fw-event-blocks' ),
		category: 'widgets',
		icon: 'location-alt',
		attributes: { title: { type: 'string', default: '' }, address: { type: 'string', default: '' } },
		edit( { attributes, setAttributes } ) {
			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( '地點', 'fw-event-blocks' ) },
						el( TextControl, { label: __( '地點名稱', 'fw-event-blocks' ), value: attributes.title, onChange: ( v ) => setAttributes( { title: v } ) } ),
						el( TextControl, { label: __( '地址', 'fw-event-blocks' ), value: attributes.address, onChange: ( v ) => setAttributes( { address: v } ) } )
					)
				),
				el( 'div', useBlockProps(), preview( 'fw/map', attributes, __( '在右側欄位輸入地址。', 'fw-event-blocks' ) ) )
			);
		},
		save: () => null,
	} );
} )( window.wp );
