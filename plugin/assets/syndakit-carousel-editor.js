/* global wp */
(() => {
    'use strict';
    const name = 'syndamorph/syndakit-carousel';
    const { createElement: h, Fragment } = wp.element;
    const { InnerBlocks, InspectorControls, useBlockProps } = wp.blockEditor;
    const { Notice, PanelBody, SelectControl } = wp.components;
    wp.blocks.registerBlockType(name, {
        apiVersion: 3,
        title: 'SyndaKit Carousel with Fallback',
        category: 'widgets',
        icon: 'images-alt2',
        attributes: { postType: { type: 'string', default: '' } },
        supports: { html: false, customClassName: false },
        transforms: { from: [{
            type: 'block', blocks: ['core/group'],
            transform: (attributes, innerBlocks) => wp.blocks.createBlock(name, {},
                [wp.blocks.createBlock('core/group', attributes, innerBlocks)]),
        }] },
        edit({ attributes, setAttributes }) {
            const props = useBlockProps();
            const { available = false, types = [] } = window.SyndaMorphCarousel || {};
            const options = [{ label: 'Keep Gutenberg fallback', value: '' }, ...types];
            if (attributes.postType && !options.some(option => option.value === attributes.postType)) {
                options.push({ label: 'Unavailable: ' + attributes.postType, value: attributes.postType });
            }
            return h(Fragment, null,
                h(InspectorControls, null, h(PanelBody, { title: 'SyndaKit source' },
                    h(SelectControl, { label: 'Content type', value: attributes.postType, options,
                        disabled: !available, onChange: postType => setAttributes({ postType }) }))),
                h('div', props,
                    h(Notice, { status: 'info', isDismissible: false }, available && attributes.postType
                        ? 'Editing the fallback below. Preview the page to see the live carousel.'
                        : 'Showing the Gutenberg fallback. Select an existing content type to opt in.'),
                    h(InnerBlocks, null)));
        },
        save() { return h(InnerBlocks.Content); },
    });
})();
