<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;

class AdditionalFilesForm extends Form
{
    public function init(): void
    {
        $this->setAttribute('id', 'ia-outbound-additional-files-form');

        $this->add([
            'name' => 'item_ids',
            'type' => Element\MultiCheckbox::class,
            'options' => ['label' => 'Items with new files'], // @translate
            'attributes' => ['class' => 'ia-publish-items-checkboxes'],
        ]);

        $this->add([
            'name' => 'preview_token',
            'type' => Element\Hidden::class,
            'attributes' => ['id' => 'additional_files_preview_token'],
        ]);

        $this->add([
            'name' => 'acknowledge',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'I understand these files will be added to the existing Internet Archive items.', // @translate
                'use_hidden_element' => true,
                'checked_value' => '1',
                'unchecked_value' => '0',
            ],
        ]);

        $this->add([
            'name' => 'submit_preview',
            'type' => Element\Submit::class,
            'attributes' => ['value' => 'Preview files'], // @translate
        ]);

        $this->add([
            'name' => 'submit_publish',
            'type' => Element\Submit::class,
            'attributes' => ['value' => 'Add files to Internet Archive'], // @translate
        ]);
    }
}
