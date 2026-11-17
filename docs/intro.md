Moving a client's Statamic site onto one built with Capell starts here. Point it at a copy of the site on disk and each collection entry arrives as an ordinary page, with its translations and address. It runs from the command line.

A dry run writes nothing. It counts entries, sites, taxonomies, navigation, assets and templates. It also lists every field and template with no home in Capell, so you know what is left to rebuild before you start.

Each entry is remembered by its Statamic ID. Running the import again skips entries that have not changed and updates those that have. Any page someone has since edited in Capell is left alone. Every run keeps a rollback report.

Antlers templates are never run or converted. They are listed by name instead. Asset files, navigation menus and taxonomy terms are counted but not copied, and users stay behind. Unpublished entries arrive as drafts.

When the run finishes, the old entries sit in the admin area as pages, ready for layouts, with the fields and templates the dry run listed still to rebuild.
