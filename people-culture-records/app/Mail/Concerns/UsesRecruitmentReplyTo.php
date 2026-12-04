<?php

namespace App\Mail\Concerns;

use App\Models\JobOpening;
use Illuminate\Mail\Mailables\Address;

trait UsesRecruitmentReplyTo
{
    /**
     * @return list<Address>
     */
    protected function recruitmentReplyTo(?JobOpening $jobOpening): array
    {
        if (! $jobOpening) {
            return [];
        }

        $jobOpening->loadMissing('recruitmentInbox');
        $inbox = $jobOpening->recruitmentInbox;

        return $inbox ? [new Address($inbox->email, $inbox->name)] : [];
    }
}
