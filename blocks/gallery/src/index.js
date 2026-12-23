/** @jsxRuntime classic */
/** @jsx createElement */
/** @jsxFrag Fragment */
// The classic JSX runtime keeps the blocks working before WordPress 6.6, which
// does not have the "react-jsx-runtime" script the automatic runtime needs.
import { createElement, Fragment } from '@wordpress/element';
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls, PanelColorSettings } from '@wordpress/block-editor';
import { 
    PanelBody, 
    RangeControl, 
    ToggleControl, 
    SelectControl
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
        const imageSizes = window.weddingPhotoUploaderGallery?.imageSizes || {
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
                    <PanelBody title={__('Gallery Settings', 'wedding-photo-uploader')}>
                        <RangeControl
                            label={__('Columns', 'wedding-photo-uploader')}
                            value={columns}
                            onChange={(value) => setAttributes({ columns: value })}
                            min={1}
                            max={6}
                        />
                        <RangeControl
                            label={__('Gutter (px)', 'wedding-photo-uploader')}
                            value={gutter}
                            onChange={(value) => setAttributes({ gutter: value })}
                            min={0}
                            max={50}
                        />
                        <SelectControl
                            label={__('Image Size', 'wedding-photo-uploader')}
                            value={imageSize}
                            options={imageSizeOptions}
                            onChange={(value) => setAttributes({ imageSize: value })}
                        />
                        <SelectControl
                            label={__('Media to Show', 'wedding-photo-uploader')}
                            value={filterType}
                            options={[
                                { value: 'both', label: __('Photos and videos', 'wedding-photo-uploader') },
                                { value: 'photo', label: __('Photos only', 'wedding-photo-uploader') },
                                { value: 'video', label: __('Videos only', 'wedding-photo-uploader') }
                            ]}
                            onChange={(value) => setAttributes({ filterType: value })}
                        />
                        <SelectControl
                            label={__('Sort By', 'wedding-photo-uploader')}
                            value={sortBy}
                            options={[
                                { value: 'date_desc', label: __('Newest first', 'wedding-photo-uploader') },
                                { value: 'date_asc', label: __('Oldest first', 'wedding-photo-uploader') },
                                { value: 'name_asc', label: __('Uploader name (A–Z)', 'wedding-photo-uploader') },
                                { value: 'name_desc', label: __('Uploader name (Z–A)', 'wedding-photo-uploader') },
                                { value: 'filename_asc', label: __('File name (A–Z)', 'wedding-photo-uploader') },
                                { value: 'filename_desc', label: __('File name (Z–A)', 'wedding-photo-uploader') }
                            ]}
                            onChange={(value) => setAttributes({ sortBy: value })}
                        />
                        <ToggleControl
                            label={__('Show Filter Buttons', 'wedding-photo-uploader')}
                            checked={showFilters}
                            onChange={(value) => setAttributes({ showFilters: value })}
                        />
                        <ToggleControl
                            label={__('Show Uploader Info', 'wedding-photo-uploader')}
                            checked={showUploaderInfo}
                            onChange={(value) => setAttributes({ showUploaderInfo: value })}
                        />
                    </PanelBody>
                    <PanelColorSettings
                        title={__('Colors', 'wedding-photo-uploader')}
                        colorSettings={[
                            {
                                value: backgroundColor,
                                onChange: (value) => setAttributes({ backgroundColor: value }),
                                label: __('Background', 'wedding-photo-uploader')
                            },
                            {
                                value: textColor,
                                onChange: (value) => setAttributes({ textColor: value }),
                                label: __('Caption text', 'wedding-photo-uploader')
                            }
                        ]}
                    />
                    <PanelBody title={__('Style Settings', 'wedding-photo-uploader')}>
                        <RangeControl
                            label={__('Caption Font Size (px)', 'wedding-photo-uploader')}
                            value={fontSize}
                            initialPosition={13}
                            allowReset
                            onChange={(value) => setAttributes({ fontSize: value })}
                            min={12}
                            max={24}
                        />
                        <RangeControl
                            label={__('Border Radius (px)', 'wedding-photo-uploader')}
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
                        <div className="wedding-gallery-preview" style={{
                            '--columns': columns,
                            '--gutter': `${gutter}px`,
                            '--background-color': backgroundColor,
                            '--text-color': textColor,
                            '--font-size': fontSize ? `${fontSize}px` : undefined,
                            '--border-radius': borderRadius !== undefined ? `${borderRadius}px` : undefined
                        }}>
                            {[...Array(columns * 2)].map((_, index) => (
                                <div key={index} className="gallery-item placeholder">
                                    <div className="gallery-image"></div>
                                    {showUploaderInfo && (
                                        <div className="photo-meta">
                                            <div className="uploader-name">{__('Guest name', 'wedding-photo-uploader')}</div>
                                            <div className="upload-date">{__('Upload date', 'wedding-photo-uploader')}</div>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                        <p className="wedding-gallery-note">
                            {__('This is a preview. The actual gallery will display approved photos from your wedding guests.', 'wedding-photo-uploader')}
                        </p>
                    </div>
                </div>
            </>
        );
    },
    
    // This block is rendered server-side
    save: () => null
});
