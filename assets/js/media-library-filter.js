/* Media Library grid view & media modal filter for approved Wedding Media. */
(function (wp) {
    'use strict';

    if (!wp || !wp.media || !wp.media.view || !wp.media.view.AttachmentFilters || !wp.media.view.AttachmentsBrowser) {
        return;
    }

    var config = window.aisleAlbumMediaFilter || {};
    var param = config.param || 'aisle_album_filter';
    var allLabel = config.allLabel || 'All media sources';
    var weddingLabel = config.weddingLabel || 'Wedding Media';

    var AisleAlbumMediaFilter = wp.media.view.AttachmentFilters.extend({
        id: 'aisle-album-media-filter',

        createFilters: function () {
            var allProps = {};
            allProps[param] = '';

            var weddingProps = {};
            weddingProps[param] = 'wedding_media';

            this.filters = {
                all: {
                    text: allLabel,
                    props: allProps,
                    priority: 10
                },
                wedding_media: {
                    text: weddingLabel,
                    props: weddingProps,
                    priority: 20
                }
            };
        }
    });

    var originalCreateToolbar = wp.media.view.AttachmentsBrowser.prototype.createToolbar;
    wp.media.view.AttachmentsBrowser.prototype.createToolbar = function () {
        originalCreateToolbar.apply(this, arguments);
        if (this.toolbar) {
            this.toolbar.set('aisleAlbumFilter', new AisleAlbumMediaFilter({
                controller: this.controller,
                model: this.collection.props,
                priority: -75
            }).render());
        }
    };
})(window.wp);
