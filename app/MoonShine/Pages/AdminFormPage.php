<?php

namespace App\MoonShine\Pages;

use App\MoonShine\Resources\AdminResource;
use Illuminate\Database\Eloquent\Model;
use MoonShine\Contracts\Core\TypeCasts\DataWrapperContract;
use MoonShine\Core\Exceptions\ResourceException;
use MoonShine\Laravel\Pages\Crud\FormPage;
use MoonShine\UI\Components\Layout\Box;

/** @extends FormPage<AdminResource, Model> */
final class AdminFormPage extends FormPage
{
    protected function fields(): iterable
    {
        $resource = $this->getResource() ?? throw ResourceException::required();

        return [Box::make($resource->editFields())];
    }

    protected function rules(DataWrapperContract $item): array
    {
        $resource = $this->getResource() ?? throw ResourceException::required();

        return $resource->validationRules($item->getOriginal());
    }
}
