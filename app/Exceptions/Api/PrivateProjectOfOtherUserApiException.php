<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class PrivateProjectOfOtherUserApiException extends ApiException
{
    public const string KEY = 'private_project_of_other_user';
}
