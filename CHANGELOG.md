# Changelog

## 1.x-dev

- New pages arrive as drafts, as from WordPress and Voyager. `--publish-from-source-status` puts entries that were published in Statamic live at once. A page from an earlier run stays as it is.
- When the person an import runs for may write on the site but not publish, new pages come in unpublished, and those that visitors can see stay as they are. The result says so.
- A translation that is unpublished on the old site no longer goes live with its page. It is left out and named in the result.
- Links from one entry to another lead to the imported page. They lost their target. A link to an entry without an address becomes plain words, and the report names the file.
- A translation without a text of its own gets the text of its original, as on the old site. It arrived empty.
- Tables come over, and so do lists that Statamic stored before version 3.4 and the words in parts the importer does not know.
- The same import runs again after it was undone, at the same addresses. A page in the bin no longer holds its address, and words that stayed on an older page are used again.
- On a site where changes wait for approval, new pages come in unpublished, and pages that visitors can see are left as they are. The result says so.
- Initial Statamic Importer package.
