<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Form\Type;

use Mautic\CategoryBundle\Form\Type\CategoryListType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Properties of the form action "Von Newsletter-Kategorien abmelden" (2.7.0).
 *
 * categories: fixed categories the form stands for.
 * category_field: optional alias of a form field whose submitted values are category IDs (e.g. a checkbox
 * group "Welche Newsletter abbestellen?"). When the field has values, they replace the fixed categories.
 */
class CategoryUnsubscribeActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('categories', CategoryListType::class, [
            'label'       => 'jw.doi.form.action.category_unsubscribe.categories',
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'tooltip' => 'jw.doi.form.action.category_unsubscribe.categories.tooltip'],
            'bundle'      => 'email',
            'multiple'    => true,
            // keep plain IDs: the entity transformer of CategoryListType only handles a single value
            'return_entity' => false,
            'required'    => false,
            'placeholder' => false,
        ]);

        $builder->add('category_field', TextType::class, [
            'label'      => 'jw.doi.form.action.category_unsubscribe.field',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'tooltip' => 'jw.doi.form.action.category_unsubscribe.field.tooltip'],
            'required'   => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'jw_doi_category_unsubscribe_action';
    }
}
