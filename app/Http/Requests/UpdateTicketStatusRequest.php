<?php

namespace App\Http\Requests;

use App\Enums\TicketStatus;
use Illuminate\Validation\Rule;

class UpdateTicketStatusRequest extends ApiFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(TicketStatus::values())],
        ];
    }
}
