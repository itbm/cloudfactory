# Theme and language of the web panel

Each user of the web panel can choose a theme and a language. The brand of the user gives the
default values. Refer to [White label](architecture.md#white-label) for the brands.

The web panel does not show or use these values yet. Only the API has them. Refer to
[API](#api).

## Themes

The panel has these themes:

- **System**: the panel uses the setting of the device of the user, light or dark.
- **Light**
- **Dark**

## Languages

The panel has these languages:

- English (`en`)

The panel keeps a language as a language tag (BCP 47).

## The value that the panel uses

The panel uses the first value that is set:

1. The choice of the user.
2. The default of the brand of the user. The administrator sets the defaults of the default
   brand with `PUT /api/v1/brand/default`. A reseller sets the defaults of its own brand with
   `PATCH /api/v1/customers/{id}`. The customers of a reseller get the defaults of the brand of
   the reseller. They do not get the defaults of the default brand.
3. The built-in value:
   - Theme: **System**.
   - Language: the language of the browser, when the panel has it. If the panel does not have
     it, the panel uses English.

The sign-in page uses the defaults of the brand of its domain, because the panel does not know
the user before the sign-in.

## API

- `GET /api/v1/me` gives the choices of the user in `interface.theme` and `interface.locale`. A
  null value means the default of the brand. The defaults are in `brand.theme` and
  `brand.locale`.
- `PATCH /api/v1/me/interface` changes the choices of the user. A field that the request does
  not have stays the same. A null value removes the choice. Only a sign-in session of the user
  can change the choices. An API token cannot change them.
- `GET /api/v1/brand` gives the defaults of the brand of the sign-in page.
- `PUT /api/v1/brand/default` changes the defaults of the default brand, with the fields `theme`
  and `locale`. Only an administrator can change them.
- `PATCH /api/v1/customers/{id}` changes the defaults of the brand of a reseller, with the
  fields `branding.theme` and `branding.locale`.

The API accepts only the themes and the languages of the panel. For another value, the API
gives the status 422.
