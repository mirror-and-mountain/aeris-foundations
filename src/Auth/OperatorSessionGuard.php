<?php

namespace MM\Aeris\Auth;

use Illuminate\Auth\SessionGuard;

class OperatorSessionGuard extends SessionGuard
{
    public function getName()
    {
        return 'login_'.$this->name.'_aeris_operator_v1';
    }

    public function getRecallerName()
    {
        return 'remember_'.$this->name.'_aeris_operator_v1';
    }
}
