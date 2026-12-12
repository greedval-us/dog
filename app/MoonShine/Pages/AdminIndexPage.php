<?php

namespace App\MoonShine\Pages;

use App\MoonShine\Resources\AdminResource;
use MoonShine\Core\Exceptions\ResourceException;
use MoonShine\Laravel\Pages\Crud\IndexPage;

/** @extends IndexPage<AdminResource> */
final class AdminIndexPage extends IndexPage
{
    protected function fields(): iterable
    {
        $resource = $this->getResource() ?? throw ResourceException::required();

        return $resource->listFields();
    }

    protected function filters(): iterable
    {
        $resource = $this->getResource() ?? throw ResourceException::required();

        return $resource->filterFields();
    }
}
