<?php

namespace App\MoonShine\Pages;

use App\MoonShine\Resources\AdminResource;
use MoonShine\Core\Exceptions\ResourceException;
use MoonShine\Laravel\Pages\Crud\DetailPage;

/** @extends DetailPage<AdminResource> */
final class AdminDetailPage extends DetailPage
{
    protected function fields(): iterable
    {
        $resource = $this->getResource() ?? throw ResourceException::required();

        return $resource->viewFields();
    }
}
