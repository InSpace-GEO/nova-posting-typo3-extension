<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Layout;

/**
 * Projects a saved layout revision into a posting-service V1 template
 * (PublishingTemplateInputV1), as the WordPress writing-adapter does:
 * one template field per mapped native field, mapped to one NOVA source field.
 */
final class TemplateProjector
{
    public static function fieldId(string $key): string
    {
        return 'f_' . substr(sha1($key), 0, 12);
    }

    public static function altFieldId(string $key): string
    {
        return self::fieldId($key . '#alt');
    }

    /**
     * @param array<string, mixed> $layout
     * @param array<string, mixed> $revision decoded revision (capture + rules)
     * @return array<string, mixed>
     */
    public static function project(array $layout, array $revision): array
    {
        $fields = [];
        $mapping = [];
        $descriptors = $revision['capture']['fields'] ?? [];
        ksort($descriptors);
        foreach ($descriptors as $key => $descriptor) {
            $rule = $revision['rules'][$key] ?? ['mode' => 'keep'];
            if (($rule['mode'] ?? '') !== 'map') {
                continue;
            }
            $purpose = (string)($rule['purpose'] ?? '');
            if (!isset(Purposes::ALL[$purpose]) || !Purposes::fits($purpose, $descriptor['type'])) {
                throw new \InvalidArgumentException(sprintf('"%s" cannot be filled with %s.', $descriptor['label'], $purpose ?: 'nothing'));
            }
            $id = self::fieldId($key);
            $fields[] = [
                'id' => $id,
                'label' => mb_substr($descriptor['group'] . ' → ' . $descriptor['label'], 0, 200),
                'kind' => Purposes::ALL[$purpose]['kind'],
                'required' => (bool)($descriptor['required'] ?? false),
            ];
            $mapping[] = ['field_id' => $id, 'source_field' => $purpose];
            if ($purpose === 'image_url') {
                // Companion field: the image's alt text travels with it (stored on the file reference).
                $fields[] = ['id' => self::altFieldId($key), 'label' => mb_substr($descriptor['group'] . ' → ' . $descriptor['label'] . ' alt text', 0, 200), 'kind' => 'text', 'required' => false];
                $mapping[] = ['field_id' => self::altFieldId($key), 'source_field' => 'image_alt'];
            }
        }
        if ($fields === []) {
            throw new \InvalidArgumentException('Map at least one field before synchronizing.');
        }

        return [
            'name' => trim((string)$layout['name']) ?: 'TYPO3 layout ' . $layout['uid'],
            'page_type' => (string)$layout['nova_page_type'],
            'enabled' => true,
            'definition' => ['version' => 1, 'fields' => $fields],
            'mapping' => ['version' => 1, 'fields' => $mapping],
        ];
    }
}
