/** @jsxRuntime classic */
/** @jsx createElement */
/** @jsxFrag Fragment */
// The classic JSX runtime keeps the blocks working before WordPress 6.6, which
// does not have the "react-jsx-runtime" script the automatic runtime needs.
import { createElement, Fragment } from '@wordpress/element';
/**
 * WordPress components for creating the block UI
 */
import { __ } from '@wordpress/i18n';

import {
  useBlockProps,
  InspectorControls,
  RichText,
  PanelColorSettings,
  ContrastChecker,
  FontSizePicker,
} from '@wordpress/block-editor';

import {
  PanelBody,
  TextControl,
  RangeControl,
  Disabled,
} from '@wordpress/components';

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @param {Object}   props               Block props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Function to set block attributes.
 *
 * @return {WPElement} Element to render.
 */
export default function Edit({ attributes, setAttributes }) {
  const {
    title,
    description,
    submitButtonText,
    borderRadius,
  } = attributes;

  const blockProps = useBlockProps();
  const cardStyle = {
    backgroundColor: attributes.backgroundColor,
    color: attributes.textColor,
    fontSize: attributes.fontSize,
    borderRadius,
  };

  return (
    <>
      <InspectorControls>
        <PanelBody title={__('Form Settings', 'aisle-album')}>
          <TextControl
            label={__('Submit Button Text', 'aisle-album')}
            value={submitButtonText}
            onChange={(value) => setAttributes({ submitButtonText: value })}
          />
          <RangeControl
            label={__('Border Radius', 'aisle-album')}
            value={parseInt(borderRadius)}
            onChange={(value) => setAttributes({ borderRadius: value + 'px' })}
            min={0}
            max={50}
          />
        </PanelBody>
        <PanelColorSettings
          title={__('Color Settings', 'aisle-album')}
          initialOpen={false}
          colorSettings={[
            {
              value: attributes.backgroundColor,
              onChange: (color) => setAttributes({ backgroundColor: color }),
              label: __('Background Color', 'aisle-album'),
            },
            {
              value: attributes.textColor,
              onChange: (color) => setAttributes({ textColor: color }),
              label: __('Text Color', 'aisle-album'),
            },
          ]}
        >
          <ContrastChecker
            backgroundColor={attributes.backgroundColor}
            textColor={attributes.textColor}
            fallbackBackgroundColor="#ffffff"
            fallbackTextColor="#1e1e1e"
          />
        </PanelColorSettings>
        <PanelBody title={__('Typography', 'aisle-album')} initialOpen={false}>
          <FontSizePicker
            value={attributes.fontSize}
            onChange={(size) => setAttributes({ fontSize: size })}
          />
        </PanelBody>
      </InspectorControls>
      
      <div {...blockProps}>
        <div className="wedding-photo-uploader-block-edit" style={cardStyle}>
          <RichText
            tagName="h2"
            className="wedding-photo-uploader-title"
            value={title}
            onChange={(value) => setAttributes({ title: value })}
            placeholder={__('Enter form title', 'aisle-album')}
          />
          
          <RichText
            tagName="p"
            className="wedding-photo-uploader-description"
            value={description}
            onChange={(value) => setAttributes({ description: value })}
            placeholder={__('Enter form description', 'aisle-album')}
          />
          
          <Disabled>
            <div className="wedding-photo-uploader-form-preview" aria-hidden="true">
              <div className="form-fields-preview">
                <div className="form-field-preview">
                  <span className="form-field-preview-label">{__('Your Name *', 'aisle-album')}</span>
                  <div className="input-preview"></div>
                </div>
                <div className="form-field-preview">
                  <span className="form-field-preview-label">{__('Select Photos & Videos *', 'aisle-album')}</span>
                  <div className="file-input-preview"></div>
                </div>
              </div>
              
              <div className="submit-button-preview">
                {submitButtonText || __('Upload Media', 'aisle-album')}
              </div>
            </div>
          </Disabled>
          
          <p className="wedding-photo-uploader-note">
            {__('This is a preview. The actual form will appear on the front end.', 'aisle-album')}
          </p>
        </div>
      </div>
    </>
  );
}
