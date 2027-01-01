Sources for vendor libs
=======================
Bundled here:

* [jquery](https://jquery.com)
* [CKEditor](http://ckeditor.com)
* [TinyMCE](https://www.tiny.cloud) 4, in `editors/`, for the default theme

Fetched by tests/tools/fetch-vendor.sh, which checks the SHA-256 of each tarball:

* [Bootstrap](https://getbootstrap.com) 5.3.9, MIT
  * https://registry.npmjs.org/bootstrap/-/bootstrap-5.3.9.tgz
  * SHA-256 06bdf78289c3c12ea99d40df84eedf6278c724c73eebf38f11f3a65b44ec8c94
* [Bootstrap Icons](https://icons.getbootstrap.com) 1.13.2, MIT
  * https://registry.npmjs.org/bootstrap-icons/-/bootstrap-icons-1.13.2.tgz
  * SHA-256 7b5960145e1ab14a49a117f96a9e5a54a94fdf07f21e302d9e4f88d73dd19f9c
* [Source Sans 3](https://github.com/adobe-fonts/source-sans), from @fontsource-variable/source-sans-3 5.3.2, SIL OFL 1.1
  * © 2023 Adobe, with Reserved Font Name 'Source' (from the font files)
  * https://registry.npmjs.org/@fontsource-variable/source-sans-3/-/source-sans-3-5.3.2.tgz
  * SHA-256 da1a5c9149222b5b58abdaf30866bcb4ef821bacf8d4302037b6e088f3300a19
* [TinyMCE](https://www.tiny.cloud) 8.12.0, in `tinymce/`, used under GPL 2.0 or later
  * https://registry.npmjs.org/tinymce/-/tinymce-8.12.0.tgz
  * SHA-256 ac98a07dfd82d9bfb2541ab7f69fa41170652d888c895d7d2a5d2b7d8da15b73

Installed by Composer (see composer.json):

* [PHPMailer](https://github.com/jimjag/PHPMailer)
* [html2text](https://github.com/jimjag/html2text.git)
* [HTMLawed](https://github.com/jimjag/HTMLawed)
* [smarty](https://github.com/jimjag/smarty)

Now part of Telaen (src/VCard.php):

* [vCard](https://github.com/jimjag/vCard-parser)

--
