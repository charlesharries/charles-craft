<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\elements\Entry;

/**
 * Moves the "Books - Simple" nested entries out of the All Books single's
 * `meta` Matrix field and into the Reading Log channel, one entry per book.
 *
 * Copies rather than re-owns: Craft has no API for turning a nested entry
 * into a section entry, so each book is recreated and the original deleted.
 * Safe to re-run: books already in the Reading Log (by title + writer) are
 * skipped, and it does nothing if there are no nested books left.
 */
class m261212_113500_move_books_to_reading_log extends Migration
{
    public function safeUp(): bool
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('readingLog');
        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle('booksSimple');
        $metaField = Craft::$app->getFields()->getFieldByHandle('meta');

        if (!$section || !$entryType || !$metaField) {
            echo "    > Reading Log section, Books - Simple type or meta field missing; nothing to do.\n";
            return true;
        }

        $nested = Entry::find()
            ->fieldId($metaField->id)
            ->typeId($entryType->id)
            ->status(null)
            ->orderBy(['elements_owners.sortOrder' => SORT_ASC])
            ->all();

        foreach ($nested as $old) {
            $writerIds = $old->getFieldValue('writer')->ids();
            $owner = $old->getOwner();

            $existing = Entry::find()
                ->sectionId($section->id)
                ->title($old->title)
                ->relatedTo($writerIds ? ['targetElement' => $writerIds] : null)
                ->status(null)
                ->exists();

            if (!$existing) {
                $new = new Entry();
                $new->sectionId = $section->id;
                $new->typeId = $entryType->id;
                $new->setAuthorIds($owner?->getAuthorIds() ?: [1]);
                $new->title = $old->title;
                $new->enabled = $old->enabled;
                $new->postDate = $old->dateCreated;
                $new->setFieldValues([
                    'writer' => $writerIds,
                    'body' => (string)$old->getFieldValue('body'),
                    'rating' => $old->getFieldValue('rating'),
                ]);

                if (!Craft::$app->getElements()->saveElement($new)) {
                    echo "    > Failed to save \"{$old->title}\": " . implode(', ', $new->getFirstErrors()) . "\n";
                    return false;
                }

                echo "    > Moved \"{$old->title}\" (#{$old->id} → #{$new->id})\n";
            }

            Craft::$app->getElements()->deleteElement($old);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261212_113500_move_books_to_reading_log cannot be reverted.\n";
        return false;
    }
}
