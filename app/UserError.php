<?php
declare(strict_types=1);

namespace Clip;

/** خطأ بيوصل للمستخدم برسالة مفهومة وكود HTTP */
class UserError extends \RuntimeException
{
    public int $status;

    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
