/** @jsxRuntime classic */
/** @jsx createElement */
/** @jsxFrag Fragment */
// The classic JSX runtime keeps the blocks working before WordPress 6.6, which
// does not have the "react-jsx-runtime" script the automatic runtime needs.
import { createElement, Fragment } from '@wordpress/element';
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import {
    useBlockProps,
    InspectorControls,
    PanelColorSettings,
    ContrastChecker
} from '@wordpress/block-editor';
import { 
    PanelBody, 
    RangeControl, 
    ToggleControl, 
    SelectControl,
    Disabled
} from '@wordpress/components';
import './style.scss';
import './editor.scss';

registerBlockType('wedding-photo-uploader/gallery', {
    edit: function Edit({ attributes, setAttributes }) {
        const blockProps = useBlockProps();
        const { 
            columns, 
            gutter, 
            imageSize, 
            showUploaderInfo,
            filterType,
            sortBy,
            showFilters,
            backgroundColor,
            textColor,
            fontSize,
            borderRadius
        } = attributes;

        // Get image sizes from localized data
        const imageSizes = window.aisleAlbumGallery?.imageSizes || {
            thumbnail: 'Thumbnail',
            medium: 'Medium',
            large: 'Large',
            full: 'Full Size'
        };

        const imageSizeOptions = Object.entries(imageSizes).map(([value, label]) => ({
            value,
            label: label.charAt(0).toUpperCase() + label.slice(1)
        }));

        return (
            <>
                <InspectorControls>
                    <PanelBody title={__('Gallery Settings', 'aisle-album')}>
                        <RangeControl
                            label={__('Columns', 'aisle-album')}
                            value={columns}
                            onChange={(value) => setAttributes({ columns: value })}
                            min={1}
                            max={6}
                        />
                        <RangeControl
                            label={__('Gutter (px)', 'aisle-album')}
                            value={gutter}
                            onChange={(value) => setAttributes({ gutter: value })}
                            min={0}
                            max={50}
                        />
                        <SelectControl
                            label={__('Image Size', 'aisle-album')}
                            value={imageSize}
                            options={imageSizeOptions}
                            onChange={(value) => setAttributes({ imageSize: value })}
                        />
                        <SelectControl
                            label={__('Media to Show', 'aisle-album')}
                            value={filterType}
                            options={[
                                { value: 'both', label: __('Photos and videos', 'aisle-album') },
                                { value: 'photo', label: __('Photos only', 'aisle-album') },
                                { value: 'video', label: __('Videos only', 'aisle-album') }
                            ]}
                            onChange={(value) => setAttributes({ filterType: value })}
                        />
                        <SelectControl
                            label={__('Sort By', 'aisle-album')}
                            value={sortBy}
                            options={[
                                { value: 'date_desc', label: __('Newest first', 'aisle-album') },
                                { value: 'date_asc', label: __('Oldest first', 'aisle-album') },
                                { value: 'name_asc', label: __('Uploader name (A–Z)', 'aisle-album') },
                                { value: 'name_desc', label: __('Uploader name (Z–A)', 'aisle-album') },
                                { value: 'filename_asc', label: __('File name (A–Z)', 'aisle-album') },
                                { value: 'filename_desc', label: __('File name (Z–A)', 'aisle-album') }
                            ]}
                            onChange={(value) => setAttributes({ sortBy: value })}
                        />
                        <ToggleControl
                            label={__('Show Filter Buttons', 'aisle-album')}
                            checked={showFilters}
                            onChange={(value) => setAttributes({ showFilters: value })}
                        />
                        <ToggleControl
                            label={__('Show Uploader Info', 'aisle-album')}
                            checked={showUploaderInfo}
                            onChange={(value) => setAttributes({ showUploaderInfo: value })}
                        />
                    </PanelBody>
                    <PanelColorSettings
                        title={__('Colors', 'aisle-album')}
                        colorSettings={[
                            {
                                value: backgroundColor,
                                onChange: (value) => setAttributes({ backgroundColor: value }),
                                label: __('Background', 'aisle-album')
                            },
                            {
                                value: textColor,
                                onChange: (value) => setAttributes({ textColor: value }),
                                label: __('Caption text', 'aisle-album')
                            }
                        ]}
                    >
                        <ContrastChecker
                            backgroundColor={backgroundColor}
                            textColor={textColor}
                            fallbackBackgroundColor="#000000"
                            fallbackTextColor="#ffffff"
                            fontSize={fontSize}
                        />
                    </PanelColorSettings>
                    <PanelBody title={__('Style Settings', 'aisle-album')}>
                        <RangeControl
                            label={__('Caption Font Size (px)', 'aisle-album')}
                            value={fontSize}
                            initialPosition={13}
                            allowReset
                            onChange={(value) => setAttributes({ fontSize: value })}
                            min={12}
                            max={24}
                        />
                        <RangeControl
                            label={__('Border Radius (px)', 'aisle-album')}
                            value={borderRadius}
                            initialPosition={10}
                            allowReset
                            onChange={(value) => setAttributes({ borderRadius: value })}
                            min={0}
                            max={20}
                        />
                    </PanelBody>
                </InspectorControls>

                <div {...blockProps}>
                    <div className="wedding-gallery-placeholder">
                        <Disabled>
                            <div
                                className="wedding-gallery-preview"
                                aria-hidden="true"
                                style={{
                                    '--columns': columns,
                                    '--gutter': `${gutter}px`,
                                    '--background-color': backgroundColor,
                                    '--text-color': textColor,
                                    '--font-size': fontSize ? `${fontSize}px` : undefined,
                                    '--border-radius': borderRadius !== undefined ? `${borderRadius}px` : undefined
                                }}
                            >
                                {[...Array(columns * 2)].map((_, index) => (
                                    <div key={index} className="gallery-item placeholder">
                                        <div className="gallery-image"></div>
                                        {showUploaderInfo && (
                                            <div className="photo-meta">
                                                <div className="uploader-name">{__('Guest name', 'aisle-album')}</div>
                                                <div className="upload-date">{__('Upload date', 'aisle-album')}</div>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </Disabled>
                        <p className="wedding-gallery-note">
                            {__('This is a preview. The actual gallery will display approved photos from your wedding guests.', 'aisle-album')}
                        </p>
                    </div>
                </div>
            </>
        );
    },
    
    // This block is rendered server-side
    save: () => null
});
