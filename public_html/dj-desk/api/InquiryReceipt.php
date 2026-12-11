<?php

declare(strict_types=1);

final class DJ_InquiryReceipt {
    public const EVENT_LABELS = [
        'Wedding' => 'Wedding',
        'School dance' => 'School dance',
        'Private party' => 'Private event',
        'Corporate' => 'Corporate event'
    ];

    public static function send(string $reference, string $type, array $inquiry): bool {
        $host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '', 2)[0]);
        if (!in_array($host, ['staging.music-matters.me', 'music-matters.me', 'www.music-matters.me'], true)) {
            return false;
        }

        $email = $inquiry['email'];
        if (!DJ_Mailer::isConfigured() || !self::allowDelivery($email)) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $inquiry['date']);
        $dateLabel = $date && $date->format('Y-m-d') === $inquiry['date'] ? $date->format('F j, Y') : 'To be confirmed';
        $timeLabels = [];
        foreach (['startTime', 'endTime'] as $field) {
            $time = $inquiry[$field];
            if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                $timeLabels[$field] = DateTimeImmutable::createFromFormat('!H:i', $time)->format('g:i A');
            }
        }

        $event = $type === 'School dance' && ($inquiry['prom'] ?? false) === true ? 'Prom' : self::EVENT_LABELS[$type];
        $summary = [
            'Reference number' => $reference,
            'Event' => $event,
            'Requested date' => $dateLabel,
            'Start time' => $timeLabels['startTime'] ?? 'To be confirmed',
            'End time' => $timeLabels['endTime'] ?? 'To be confirmed',
            'Venue' => $inquiry['venue'] ?: 'To be confirmed',
            'Expected guests' => (string)$inquiry['guests']
        ];
        $organization = $inquiry['organization'] ?? '';
        if (is_string($organization) && preg_match('/^.{1,300}/us', trim($organization), $match)) {
            $summary['Organization'] = preg_replace('/\s+/u', ' ', $match[0]);
        }

        $selection = is_array($inquiry['selection'] ?? null) ? $inquiry['selection'] : [];
        $package = $selection['id'] ?? '';
        if ($type === 'Wedding') {
            $weddingPackage = match ($package) {
                'full' => ['The Full Wedding Experience', 5.5],
                'gold' => ['The Gold Standard Package', 5],
                'basic' => ['Just The Basic’s Package', 4],
                'essentials' => ['Essential’s Package', 4],
                default => null
            };
            if ($weddingPackage) $summary['Requested package'] = $weddingPackage[0];
            $hours = $weddingPackage[1] ?? 0;
            $summary['Ceremony coverage'] = !empty($inquiry['ceremony']) ? 'Requested' : 'Not requested';
            $summary['Cocktail hour'] = !empty($inquiry['cocktail']) ? 'Requested' : 'Not requested';
        } elseif ($type === 'School dance') {
            $hours = match ($package) {
                'standard2' => 2,
                'standard3' => 3,
                'standard4', 'prom' => 4,
                default => 0
            };
            if ($package === 'prom') $summary['Requested package'] = 'The Total Prom Experience';
        } else {
            $hours = filter_var($selection['djHours'] ?? null, FILTER_VALIDATE_FLOAT);
        }
        if ($hours > 0 && $hours <= 24) {
            if ($type === 'Wedding' || $type === 'School dance') {
                $extra = filter_var($selection['extraHalfHours'] ?? null, FILTER_VALIDATE_INT);
                $hours += max(0, min(4, (int)$extra)) / 2;
            }
            $summary['DJ coverage'] = "$hours hours";
        }

        $upgrades = [];
        $lightingSelection = is_string($selection['lighting'] ?? null) ? $selection['lighting'] : '';
        $lighting = $lightingSelection === 'advancedUplighting' ? ['advanced', 'uplighting'] : explode('+', $lightingSelection);
        $lightingLabels = [
            'uplighting' => 'Wireless uplighting',
            'advanced' => 'Advanced dance-floor lighting',
            'premium' => 'Premium Lighting Package',
            'leafSpinner' => 'Moving-head lighting upgrade'
        ];
        if ($type === 'School dance' && $package === 'prom') unset($lightingLabels['advanced']);
        foreach (array_unique($lighting) as $upgrade) {
            if (isset($lightingLabels[$upgrade])) $upgrades[] = $lightingLabels[$upgrade];
        }
        if (($selection['glow'] ?? false) === true) $upgrades[] = 'Glow Party';
        $foamSticks = filter_var($selection['foamSticks'] ?? null, FILTER_VALIDATE_INT);
        if (in_array($foamSticks, [50, 100, 150, 200], true)) $upgrades[] = "$foamSticks LED foam sticks";
        if ($upgrades) $summary['Requested upgrades'] = implode(', ', $upgrades);

        if ($type === 'Corporate') {
            $equipment = [];
            foreach ([
                'microphones' => 'Wireless desktop conference microphone system',
                'pa' => 'Professional PA sound reinforcement',
                'projector' => 'Projector and presentation screen'
            ] as $key => $label) {
                $days = filter_var($selection[$key] ?? null, FILTER_VALIDATE_INT);
                if ($days === false || $days < 1 || $days > 100) continue;
                $equipment[] = "$label ($days " . ($days === 1 ? 'day)' : 'days)');
            }
            if ($equipment) {
                $summary['Requested A/V services'] = implode(', ', $equipment);
                $summary['Dedicated A/V technician'] = 'Hours to be confirmed during consultation';
            }
        }

        $welcome = 'Thank you for reaching out about your event! I’ve received your inquiry. Please give me up to 24 hours to review your request and get back to you personally.';
        $status = 'Your requested date is awaiting my review. Please keep your reference number handy.';
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<p style="font-size:15px;line-height:1.6;color:#e2e8f0;margin:0 0 20px;">' . $escape($welcome) . '</p>'
            . '<h2 style="margin:0 0 12px;color:#ffffff;font-size:18px;">Your request at a glance</h2>'
            . '<div style="background:#121812;border:1px solid #33422f;border-radius:8px;padding:16px 20px;margin:0 0 22px;">'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;color:#e2e8f0;">';
        $plain = $welcome . "\n\nYour request at a glance\n";
        foreach ($summary as $label => $value) {
            $body .= '<tr>'
                . '<td style="padding:6px 12px 6px 0;vertical-align:top;width:165px;"><strong style="color:#b6ff35;">' . $escape($label) . ':</strong></td>'
                . '<td style="padding:6px 0;vertical-align:top;color:#ffffff;">' . $escape($value) . '</td>'
                . '</tr>';
            $plain .= "$label: $value\n";
        }
        $body .= '</table></div>'
            . '<p style="font-size:14px;line-height:1.6;color:#cbd5e1;margin:0 0 16px;">' . $escape($status) . '</p>'
            . '<p style="font-size:14px;line-height:1.6;color:#e2e8f0;margin:0;">Thanks,<br><strong style="color:#ffffff;">DJ Jesse B</strong></p>';
        $plain .= "\n$status\n\nThanks,\nDJ Jesse B";

        $title = 'I received your ' . strtolower($event) . ' inquiry';
        // Public acknowledgments go to the submitted address including on Staging.
        $result = DJ_Mailer::send($email, "$title | DJ Jesse B", DJ_Mailer::wrapBrandedTemplate($title, $body), [
            'text' => $plain,
            'idempotency_key' => 'inquiry-receipt/' . $reference
        ]);
        return !empty($result['ok']);
    }

    // Limit email attempts independently of saving the inquiry.
    private static function allowDelivery(string $email): bool {
        // Share the existing receipt limits across all public inquiry types.
        $table = DJ_Database::get_table_name('school_receipt_limits');
        $db = DJ_Database::pdo();
        $db->exec("CREATE TABLE IF NOT EXISTS $table (
            bucket_key varchar(64) NOT NULL PRIMARY KEY,
            hour_bucket int NOT NULL,
            attempts int NOT NULL
        )");
        $hour = intdiv(time(), 3600);
        DJ_Database::query("DELETE FROM $table WHERE hour_bucket < ?", [$hour - 1]);
        $insert = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $limits = [
            'ip:' . ($_SERVER['REMOTE_ADDR'] ?? '') => 12,
            'email:' . strtolower($email) => 3
        ];
        foreach ($limits as $identity => $limit) {
            $key = hash('sha256', "$hour:$identity");
            DJ_Database::query("$insert INTO $table (bucket_key, hour_bucket, attempts) VALUES (?, ?, 0)", [$key, $hour]);
            $updated = DJ_Database::query("UPDATE $table SET attempts = attempts + 1 WHERE bucket_key = ? AND attempts < ?", [$key, $limit]);
            if ($updated->rowCount() !== 1) return false;
        }
        return true;
    }
}
