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
  FontSizePicker,
} from '@wordpress/block-editor';

import {
  PanelBody,
  TextControl,
  RangeControl,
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
        <PanelBody title={__('Form Settings', 'wedding-photo-uploader')}>
          <TextControl
            label={__('Submit Button Text', 'wedding-photo-uploader')}
            value={submitButtonText}
            onChange={(value) => setAttributes({ submitButtonText: value })}
          />
          <RangeControl
            label={__('Border Radius', 'wedding-photo-uploader')}
            value={parseInt(borderRadius)}
            onChange={(value) => setAttributes({ borderRadius: value + 'px' })}
            min={0}
            max={50}
          />
        </PanelBody>
        <PanelColorSettings
          title={__('Color Settings', 'wedding-photo-uploader')}
          initialOpen={false}
          colorSettings={[
            {
              value: attributes.backgroundColor,
              onChange: (color) => setAttributes({ backgroundColor: color }),
              label: __('Background Color', 'wedding-photo-uploader'),
            },
            {
              value: attributes.textColor,
              onChange: (color) => setAttributes({ textColor: color }),
              label: __('Text Color', 'wedding-photo-uploader'),
            },
          ]}
        />
        <PanelBody title={__('Typography', 'wedding-photo-uploader')} initialOpen={false}>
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
            placeholder={__('Enter form title', 'wedding-photo-uploader')}
          />
          
          <RichText
            tagName="p"
            className="wedding-photo-uploader-description"
            value={description}
            onChange={(value) => setAttributes({ description: value })}
            placeholder={__('Enter form description', 'wedding-photo-uploader')}
          />
          
          <div className="wedding-photo-uploader-form-preview">
            <div className="form-fields-preview">
              <div className="form-field-preview">
                <label>{__('Your Name *', 'wedding-photo-uploader')}</label>
                <div className="input-preview"></div>
              </div>
              <div className="form-field-preview">
                <label>{__('Select Photos & Videos *', 'wedding-photo-uploader')}</label>
                <div className="file-input-preview"></div>
              </div>
            </div>
            
            <div className="submit-button-preview">
              {submitButtonText || __('Upload Media', 'wedding-photo-uploader')}
            </div>
          </div>
          
          <p className="wedding-photo-uploader-note">
            {__('This is a preview. The actual form will appear on the front end.', 'wedding-photo-uploader')}
          </p>
        </div>
      </div>
    </>
  );
}
