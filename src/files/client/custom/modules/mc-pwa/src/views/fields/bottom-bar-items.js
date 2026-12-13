/**
 * MC PWA – bottom navigation bar buttons.
 *
 * Reuses the core Tab List editor (Administration → User Interface):
 * drag-and-drop ordering, adding entity tabs, and custom URL buttons
 * with a label, icon, icon color and access options.
 */
define(['views/settings/fields/tab-list'], (Dep) => {

    return class extends Dep {

        noGroups = true
        noDelimiters = true

        addItemModalView = 'mc-pwa:views/modals/bottom-bar-add'
    };
});
