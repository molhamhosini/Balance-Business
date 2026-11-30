<?php

namespace App\Filament\Admin\Pages\Auth;

use App\Support\DocImage;
use Filament\Forms;
use Filament\Forms\Form;

/** Each user keeps their own name, English name and signature (printed on the invoices they issue). */
class EditProfile extends \Filament\Pages\Auth\EditProfile
{
    public function form(Form $form): Form
    {
        return $form->schema([
            $this->getNameFormComponent(),
            Forms\Components\TextInput::make('name_en')->label(__('Name (English)'))->maxLength(255),
            $this->getEmailFormComponent(),
            DocImage::upload(Forms\Components\FileUpload::make('signature_path')->label(__('Signature')), 'signatures'),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }
}
