# More than 62 content languages

Deutsch: [Mehr als 62 Sprachen für Inhalte](ger-de/content-languages.md)

A content language has one of 62 places in the language masks of the database. On a database shared with Exponential,
a website can have more languages than that. They are switched on in Exponential.

## What the platform does with them

It reads and saves content, names, URL aliases, content types, object states and the list of languages in all languages.
The number of a language without a place starts at 1000000001. The platform and Exponential store them in the same way.

Versions up to 7.5.45 do not save anything on such a website. They say so in the message, and nothing is changed.

## Switching them on

1. Bring every platform on this database to a version after 7.5.45. Where the TagsBundle is used, it needs a version that can
   save in these languages as well; the command in step 2 says when the installed one cannot. Exponential cannot see a
   second platform on the database.
2. Run `php bin/console exponential:languages:prepare`. It adds the tables these languages need, where they are missing,
   and notes in the database, for Exponential, that the platform can save in these languages. It changes no content, and
   running it again changes nothing. A new installation with `ezplatform:install` has both already.
3. Switch them on in Exponential with `./console exp:language:extra enable`. The command says what is missing, and when
   to run it a second time.

## The right to read ezsite_data

The platform reads in the table `ezsite_data` whether the website has more than 62 languages. When it cannot read that,
it saves nothing: going on without knowing it could lose translations.

- **The database fails for a moment:** the message says that this is usually temporary. The answer is kept in the cache
  for five minutes, and it is used in that time.
- **The database user is not allowed to read the table:** the message names the table. Give the user the right to read it.
  A user of an ordinary installation has the right.
- **There is no such table:** the website has no more than 62 languages, and everything works.

## Limits of the languages without a place

Exponential has these limits too.

- **Main language:** content, content types, object states and their groups need a main language with a place. The others
  are translations.
- **Options of a selection field:** a language without a place uses the options of the main language. Options of its own
  are refused before anything is saved, and the message names the field and the language. Use the options of the main
  language there, or give the language one of the 62 places. Names and descriptions of fields can be translated into
  every language.
- **URL aliases:** a location has an address in a language without a place only next to one in a language with a place.
  A custom URL alias in such a language can lead to a destination of up to 255 bytes; a longer one is refused before
  anything is saved.
