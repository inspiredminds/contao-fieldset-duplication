<?php

declare(strict_types=1);

/*
 * (c) INSPIRED MINDS
 */

namespace InspiredMinds\ContaoFieldsetDuplication\EventListener;

use Contao\Database;
use Contao\Form;
use Contao\FormFieldModel;
use Contao\FrontendTemplate;
use Contao\StringUtil;
use Contao\Widget;
use InspiredMinds\ContaoFieldsetDuplication\Helper\FieldHelper;
use Symfony\Component\HttpFoundation\RequestStack;
use Terminal42\MultipageFormsBundle\FormManagerFactoryInterface;

class FormHookListener
{
    public const TABLE_FIELD = 'fieldset_duplicates';

    public function __construct(
        private RequestStack $requestStack,
        private FieldHelper $fieldHelper,
        private FormManagerFactoryInterface|null $formManagerFactory = null,
    ) {
    }

    public function onLoadFormField(Widget $widget, string $formId, array $data, Form $form): Widget
    {
        // Apply the ID generated in onCompileFormFields(), if applicable
        if ($widget->duplicateId) {
            $widget->id = $widget->duplicateId;
        }

        if ($this->fieldHelper->isFieldsetStart($widget) && $widget->allowDuplication && !str_contains($widget->name, '_duplicate_')) {
            $arrClasses = !empty($widget->class) ? explode(' ', $widget->class) : [];
            $arrClasses[] = 'allow-duplication';
            $arrClasses[] = 'duplicate-fieldset-'.$widget->id;

            if (!empty($widget->maxDuplicationRows)) {
                $arrClasses[] = 'duplicate-fieldset-maxRows-'.$widget->maxDuplicationRows;
            }

            if (!empty($widget->doNotCopyExistingValues)) {
                $arrClasses[] = 'duplicate-fieldset-donotcopy';
            }

            $widget->class = implode(' ', $arrClasses);
        }

        return $widget;
    }

    public function onCompileFormFields(array $fields, $formId, Form $objForm): array
    {
        static $alreadyProcessed = false;

        // Ensure the listener is called only once (e.g. in combination with MPForms)
        if ($alreadyProcessed) {
            return $fields;
        }

        $alreadyProcessed = true;
        $submittedData = [];

        // Get the submitted data from the request
        if ($request = $this->requestStack->getCurrentRequest()) {
            $submittedData = $request->request->all();
        }

        // Get the submitted data from MPForms
        if ([] === $submittedData && ($this->formManagerFactory || class_exists(\MPFormsFormManager::class)) && $objForm->id) {
            if ($this->formManagerFactory) {
                $manager = $this->formManagerFactory->forFormId((int) $objForm->id);

                try {
                    $step = $manager->getCurrentStep();

                    if ($manager->hasStep($step)) {
                        $submittedData = $manager->getDataOfStep($manager->getCurrentStep())->getOriginalPostData()->all();
                    }
                } catch (\InvalidArgumentException) {
                    // noop
                }
            } else {
                $manager = new \MPFormsFormManager($objForm->id);
                $submittedData = $manager->getDataOfStep($manager->getCurrentStep())['originalPostData'] ?? [];
            }

            unset($manager);
        }

        // check if form was submitted
        if (($submittedData['FORM_SUBMIT'] ?? null) === $formId) {
            $fieldsetGroups = $this->buildFieldsetGroups($fields);

            $processed = [];
            $fieldsetDuplicates = [];

            // search for duplicates
            foreach (array_keys($submittedData) as $duplicateName) {
                // check if already processed
                if (\in_array($duplicateName, $processed, true)) {
                    continue;
                }

                // check if it is a duplicate
                if (false !== ($intPos = strpos($duplicateName, '_duplicate_'))) {
                    // get the non duplicate name
                    $originalName = substr($duplicateName, 0, $intPos);

                    // get the duplicate number
                    preg_match_all('!\d+!', $duplicateName, $numberMatches);
                    $duplicateNumber = (int) end($numberMatches[0]);

                    // clone the fieldset
                    foreach ($fieldsetGroups as $fieldsetGroup) {
                        foreach ($fieldsetGroup as $field) {
                            if ($field->name === $originalName) {
                                // new sorting base number
                                $sorting = $fieldsetGroup[\count($fieldsetGroup) - 1]->sorting;

                                $duplicatedFields = [];

                                foreach ($fieldsetGroup as $field) {
                                    // set the actual duplicate name
                                    $duplicateName = $field->name.'_duplicate_'.$duplicateNumber;

                                    // clone the field
                                    $clone = clone $field;

                                    // remove allow duplication class
                                    if ($this->fieldHelper->isFieldsetStart($clone)) {
                                        $clone->class = implode(' ', array_diff(explode(' ', $clone->class ?? ''), ['allow-duplication']));
                                        $clone->class .= ($clone->class ? ' ' : '').'duplicate-fieldset-'.$field->id.' duplicate';
                                    }

                                    // Generate a faux ID. Since Contao 5.0 we cannot apply this to the `id`
                                    // field of the model directly, as only integers are allowed there.
                                    // The generated ID will then be set in onLoadFormField().
                                    $clone->duplicateId = $field->id.'_duplicate_'.$duplicateNumber;

                                    // set the original id
                                    $clone->originalId = $field->id;

                                    // set the name
                                    $clone->name = $duplicateName;

                                    // set the sorting
                                    $clone->sorting = ++$sorting;

                                    // add the clone
                                    $duplicatedFields[] = $clone;

                                    // add to processed
                                    $processed[] = $duplicateName;
                                }

                                $fieldsetDuplicates[] = $duplicatedFields;

                                break 2;
                            }
                        }
                    }
                }
            }

            // reverse the fieldset duplicates
            $fieldsetDuplicates = array_reverse($fieldsetDuplicates);

            // process $fields
            $fields = array_values($fields);

            // go through the duplicated fieldsets
            foreach ($fieldsetDuplicates as $duplicatedFieldset) {
                // search for the stop field - the last one, because a group can contain nested fieldsets and only
                // its own stop field marks the position the duplicate has to be inserted after
                $stopId = null;

                foreach (array_reverse($duplicatedFieldset) as $duplicatedField) {
                    if ($this->fieldHelper->isFieldsetStop($duplicatedField)) {
                        $stopId = $duplicatedField->originalId;
                        break;
                    }
                }

                // search for the index position of the original stop field
                if (null !== $stopId) {
                    $stopIdx = null;

                    for ($i = 0; $i < \count($fields); ++$i) {
                        if ($fields[$i]->id === $stopId) {
                            $stopIdx = $i;
                            break;
                        }
                    }

                    // insert fields after original stop field
                    if (null !== $stopIdx) {
                        array_splice($fields, $stopIdx + 1, 0, $duplicatedFieldset);
                    }
                }
            }
        }

        // return the fields
        return $fields;
    }

    public function onStoreFormData(array $set, Form $form): array
    {
        $newSet = [];
        $duplicateFieldsData = [];

        foreach ($set as $name => $value) {
            if (str_contains($name, '_duplicate_')) {
                $duplicateFieldsData[$name] = $value;
                continue;
            }

            $newSet[$name] = $value;
        }

        if ([] !== $duplicateFieldsData && Database::getInstance()->fieldExists(self::TABLE_FIELD, $form->targetTable)) {
            $newSet['fieldset_duplicates'] = json_encode($duplicateFieldsData, JSON_THROW_ON_ERROR);
        }

        return $newSet;
    }

    public function onPrepareFormData(array &$submittedData, array $labels, array $fields, Form $form): void
    {
        $fieldsetGroups = $this->buildFieldsetGroups($fields, true);
        $values = $this->groupFieldsetValues($fieldsetGroups, $submittedData);

        foreach ($values as $row) {
            if (!$row['config']->allowDuplication) {
                continue;
            }

            $templateFormats = StringUtil::deserialize($row['config']->notificationTokenTemplates, true);

            foreach ($templateFormats as $format) {
                if (!$format['format'] || !$format['template']) {
                    continue;
                }

                $template = new FrontendTemplate($format['template']);
                $template->setDebug(false);
                $template->setData(
                    [
                        'labels' => $labels,
                        'form' => $form,
                        'config' => $row['config'],
                        'values' => $row['data'],
                    ],
                );

                $submittedData[$row['config']->name.'_'.$format['format']] = $template->parse();
            }
        }
    }

    /**
     * Returns the generated faux ID of a field if present and otherwise its regular ID.
     * This is helpful in buildFieldsetGroups() in order to identify fieldsets by their
     * faux id, so their group does not overwrite the group of the original fieldset.
     */
    private function getFieldId(Widget|FormFieldModel $field): int|string
    {
        return $field->duplicateId ?: $field->id;
    }

    /**
     * @param array|array<Widget>|array<FormFieldModel> $fields
     */
    private function buildFieldsetGroups(array $fields, bool $allowedDuplicationOnly = false): array
    {
        // field set groups
        $fieldsetGroups = [];

        // fielset group stack
        $fieldsetGroupStack = [];

        // field set group
        $fieldsetGroup = [];

        // number of nested fieldsets without duplication within the current group
        $nestedFieldsets = 0;

        // go through each field
        foreach ($fields as $field) {
            // Fieldsets without duplication inside an open group belong to that group - they are used for layout
            // and must be duplicated together with it, otherwise the group would be split into several groups and
            // each part would be inserted after its own fieldset stop.
            if ([] !== $fieldsetGroup && !$field->allowDuplication && $this->fieldHelper->isFieldset($field)) {
                if ($this->fieldHelper->isFieldsetStart($field)) {
                    ++$nestedFieldsets;
                    $fieldsetGroup[] = $field;

                    continue;
                }

                if ($nestedFieldsets > 0 && $this->fieldHelper->isFieldsetStop($field)) {
                    --$nestedFieldsets;
                    $fieldsetGroup[] = $field;

                    continue;
                }
            }

            // check if we can process duplicates
            if ($this->fieldHelper->isFieldsetStart($field) && (!$allowedDuplicationOnly || $field->allowDuplication)) {
                // check if nested fieldsets are detected and ensure fields are collected
                if ([] !== $fieldsetGroupStack) {
                    $fieldsetGroups[$this->getFieldId($fieldsetGroup[0])] = $fieldsetGroup;
                    $fieldsetGroup = [];
                }

                $fieldsetGroup[] = $field;
                $fieldsetGroupStack[] = $this->getFieldId($field);
            } elseif ($this->fieldHelper->isFieldsetStop($field) && (!$allowedDuplicationOnly || ($fieldsetGroup[0] ?? null)?->allowDuplication)) {
                $groupId = array_pop($fieldsetGroupStack);
                $fieldsetGroup[] = $field;
                $fieldsetGroups[$groupId] = $fieldsetGroup;

                // Check if nested fieldset are used and restore the out fieldset group
                if ($fieldsetGroupStack) {
                    $fieldsetGroup = $fieldsetGroups[current($fieldsetGroupStack)];
                } else {
                    $fieldsetGroup = [];
                }
            } elseif ([] !== $fieldsetGroup) {
                $fieldsetGroup[] = $field;
            }
        }

        return $fieldsetGroups;
    }

    private function groupFieldsetValues(array $fieldsetGroups, array $submittedData): array
    {
        $data = [];

        foreach ($fieldsetGroups as $fieldsetGroup) {
            $row = [];
            $referenceGroup = $fieldsetGroup[0]->originalId > 0
                ? $fieldsetGroups[$fieldsetGroup[0]->originalId]
                : $fieldsetGroup;

            foreach ($fieldsetGroup as $formFieldIndex => $formFieldModel) {
                if (\array_key_exists($formFieldModel->name, $submittedData)) {
                    $row[$referenceGroup[$formFieldIndex]->name] = $submittedData[$formFieldModel->name];
                }
            }

            $data[$referenceGroup[0]->id]['config'] = $referenceGroup[0];
            $data[$referenceGroup[0]->id]['data'][] = $row;
        }

        return $data;
    }
}
