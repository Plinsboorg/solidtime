<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class ProjectCanNotBeMadePrivateApiException extends ApiException
{
    public const string KEY = 'project_can_not_be_made_private';
}
