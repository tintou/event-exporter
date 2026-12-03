#!/usr/bin/env python3
"""Imports ICS feeds into a Mobilizon group (Python port of the event-parser ICS automation).

Usage: import_events.py [--state FILE] [--dry-run] FEED...   (FEED: path or URL)
Env (all required unless --dry-run): MBZ_URL, MBZ_EMAIL, MBZ_PASSWORD, MBZ_GROUP (group username),
       MBZ_ACTOR (username of the organizer identity)
"""
import argparse
import hashlib
import json
import mimetypes
import os
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from urllib.parse import urlparse

import icalendar
import recurring_ical_events
import requests

UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0'
PICTURE_FIELD = 'p...i...c...t...u...r...e...m.e.d.i.a.file'
SAVE_INTERVAL = 0.5  # seconds between writes

SAVE_MUTATION = """mutation %(op)s(
    %(id_decl)s$attributedToId: ID,
    $organizerActorId: ID!,
    $title: String!,
    $description: String!,
    $beginsOn: DateTime!,
    $endsOn: DateTime,
    $onlineAddress: String,
    $status: EventStatus,
    $picture: MediaInput,
    $tags: [String],
    $physicalAddress: AddressInput,
    $options: EventOptionsInput,
    $metadata: [EventMetadataInput],
    $draft: Boolean
) {
    %(op)s(
        %(id_arg)sattributedToId: $attributedToId,
        organizerActorId: $organizerActorId,
        title: $title,
        description: $description,
        beginsOn: $beginsOn,
        endsOn: $endsOn,
        onlineAddress: $onlineAddress,
        status: $status,
        picture: $picture,
        tags: $tags,
        physicalAddress: $physicalAddress,
        options: $options,
        metadata: $metadata,
        draft: $draft
    ) { id uuid }
}"""


MAX_CONSECUTIVE_ERRORS = 5


def log(msg):
    print(msg, flush=True)


def finish(counts):
    log(json.dumps(counts))
    return 1 if counts['errors'] else 0


def is_valid_url(value):
    p = urlparse(str(value))
    return p.scheme in ('http', 'https') and bool(p.netloc)


def to_utc(value):
    if isinstance(value, datetime):
        return value.replace(tzinfo=timezone.utc) if value.tzinfo is None else value.astimezone(timezone.utc)
    return datetime(value.year, value.month, value.day, tzinfo=timezone.utc)


def iso(dt):
    return dt.strftime('%Y-%m-%dT%H:%M:%S.000Z')


def text(value):
    return str(value) if value is not None else ''


# --- ICS parsing -------------------------------------------------------------------------------

def load_feed(source):
    if is_valid_url(source):
        r = requests.get(source, headers={'User-Agent': UA}, timeout=30)
        r.raise_for_status()
        data = r.content
    else:
        with open(source, 'rb') as f:
            data = f.read()
    return icalendar.Calendar.from_ical(data)


def categories(comp):
    cats = comp.get('CATEGORIES')
    if cats is None:
        return []
    out = []
    for c in cats if isinstance(cats, list) else [cats]:
        out.extend(str(x) for x in getattr(c, 'cats', [c]))
    return [t for t in out if t]


def picture_url(comp):
    for prop in ('IMAGE', 'ATTACH'):
        val = comp.get(prop)
        if isinstance(val, list):
            val = val[0] if val else None
        if val is None:
            continue
        fmt = val.params.get('FMTTYPE') if hasattr(val, 'params') else None
        if is_valid_url(val) and (not fmt or fmt.startswith('image')):
            return str(val)
    return None


def parse_event(comp, uid):
    summary = text(comp.get('SUMMARY')).strip()
    if not summary:
        return None
    start = comp.get('DTSTART').dt
    end_prop = comp.get('DTEND')
    begins = to_utc(start)
    ends = to_utc(end_prop.dt) if end_prop is not None else None
    if ends is not None and ends <= begins:
        ends = None

    description = text(comp.get('DESCRIPTION')).replace('\n', '</br>')
    alt = comp.get('X-ALT-DESC') or comp.get('ALT-DESC')
    if alt is not None and str(alt.params.get('FMTTYPE', '')).startswith('text/html') and str(alt):
        description = re.sub(r'\\(.)', lambda m: '\n' if m.group(1) in 'nN' else m.group(1), str(alt))

    geo = comp.get('GEO')
    geom = None
    if geo is not None and (geo.latitude or geo.longitude):
        geom = f'{geo.longitude};{geo.latitude}'

    has_time = isinstance(start, datetime)
    event = {
        'title': summary,
        'description': description,
        'beginsOn': iso(begins),
        'endsOn': iso(ends) if ends else None,
        'status': text(comp.get('STATUS')).upper() or 'CONFIRMED',
        'tags': categories(comp),
        'physicalAddress': {
            'description': text(comp.get('LOCATION')),
            'street': None, 'locality': None, 'postalCode': None, 'country': None,
            'geom': geom,
        },
        'metadata': [],
        'draft': False,
        'options': {
            'showStartTime': has_time,
            'showEndTime': has_time,
            'showRemainingAttendeeCapacity': False,
            'hideNumberOfParticipants': True,
        },
        'uid': uid,
    }
    if event['status'] not in ('TENTATIVE', 'CONFIRMED', 'CANCELLED'):
        event['status'] = 'CONFIRMED'

    url = comp.get('URL')
    if url is not None and is_valid_url(url):
        event['onlineAddress'] = str(url)

    # Only a validator (ETag...) is stored; the image is downloaded when the event is new or modified.
    pic = picture_url(comp)
    if pic:
        event['pictureSource'] = {'url': pic, 'validator': fetch_image_validator(pic)}
    return event, (ends or begins)


def parse_feed(cal, now):
    """Yields upcoming events; recurring occurrences get a unique uid."""
    recurring = {text(c.get('UID')) for c in cal.walk('VEVENT') if c.get('RRULE') is not None}
    for comp in recurring_ical_events.of(cal).between(now, now + timedelta(days=365)):
        uid = text(comp.get('UID'))
        if uid in recurring:
            uid = f"{uid}-{int(to_utc(comp.get('DTSTART').dt).timestamp() * 1000)}"
        try:
            parsed = parse_event(comp, uid)
        except Exception as e:
            log(f'  error parsing {uid}: {e}')
            continue
        if parsed and parsed[1] >= now:
            yield parsed[0]


# --- pictures ----------------------------------------------------------------------------------

def fetch_image_validator(url):
    try:
        r = requests.head(url, headers={'User-Agent': UA}, timeout=20, allow_redirects=True)
        return r.headers.get('etag') or r.headers.get('last-modified')
    except requests.RequestException:
        return None


def download_picture(url):
    r = requests.get(url, headers={'User-Agent': UA}, timeout=60)
    r.raise_for_status()
    ctype = r.headers.get('content-type', '').split(';')[0].strip()
    if not ctype.startswith('image'):
        return None
    ext = {'image/jpeg': 'jpg'}.get(ctype) or (mimetypes.guess_extension(ctype) or '').lstrip('.')
    return {'name': f'event_banner.{ext}', 'content': r.content, 'type': ctype}


# --- Mobilizon API -----------------------------------------------------------------------------

class Mobilizon:
    def __init__(self, base_url):
        self.api = base_url.rstrip('/') + '/api'
        self.session = requests.Session()
        self.session.headers['User-Agent'] = UA
        self.access_token = None
        self.refresh_token = None

    def login(self, email, password):
        data = self.call(
            'mutation($e:String!,$p:String!){login(email:$e,password:$p){accessToken refreshToken}}',
            {'e': email, 'p': password}, auth=False)['login']
        self.access_token, self.refresh_token = data['accessToken'], data['refreshToken']

    def refresh(self):
        data = self.call(
            'mutation($t:String!){refreshToken(refreshToken:$t){accessToken refreshToken}}',
            {'t': self.refresh_token}, auth=False)['refreshToken']
        self.access_token, self.refresh_token = data['accessToken'], data['refreshToken']

    def call(self, query, variables, picture=None, auth=True, retry=True):
        headers = {'Authorization': f'Bearer {self.access_token}'} if auth and self.access_token else {}
        if picture:
            files = {
                'query': (None, query),
                'variables': (None, json.dumps(variables)),
                PICTURE_FIELD: (picture['name'], picture['content'], picture['type']),
            }
            r = self.session.post(self.api, files=files, headers=headers, timeout=120)
        else:
            r = self.session.post(self.api, json={'query': query, 'variables': variables},
                                  headers=headers, timeout=120)
        try:
            body = r.json()
        except ValueError:
            if r.status_code >= 500:
                title = re.search(r'<title>(.*?)</title>', r.text, re.S)
                raise RuntimeError(f'HTTP {r.status_code}: {(title.group(1) if title else r.text)[:200].strip()}')
            r.raise_for_status()
            raise
        errors = body.get('errors')
        if (errors or r.status_code == 401) and auth and retry and self.refresh_token:
            blob = json.dumps(errors or '').lower()
            if r.status_code == 401 or 'token' in blob or 'unauthorized' in blob:
                self.refresh()
                return self.call(query, variables, picture, auth, retry=False)
        if errors:
            raise RuntimeError(json.dumps(errors, ensure_ascii=False)[:500])
        return body['data']

    def actor_id(self, preferred):
        actors = self.call('query{loggedUser{actors{id preferredUsername}}}', {})['loggedUser']['actors']
        for a in actors:
            if a['preferredUsername'] == preferred.lstrip('@'):
                return a['id']
        raise RuntimeError(f'identity {preferred!r} not found')

    def group_id(self, name):
        return self.call('query($n:String!){group(preferredUsername:$n){id}}', {'n': name})['group']['id']

    def group_events(self, name):
        events, page = [], 1
        while True:
            d = self.call(
                'query($n:String!,$p:Int){group(preferredUsername:$n){organizedEvents(page:$p,limit:100)'
                '{total elements{id uuid title beginsOn}}}}', {'n': name, 'p': page})
            block = d['group']['organizedEvents']
            events.extend(block['elements'])
            if not block['elements'] or len(events) >= block['total']:
                return events
            page += 1

    def update_applied(self, uuid, event):
        d = self.call('query($u:UUID!){event(uuid:$u){title beginsOn endsOn physicalAddress{geom}}}', {'u': uuid})['event']
        geom = (event.get('physicalAddress') or {}).get('geom')
        return (d['title'] == event['title'] and d['beginsOn'][:16] == event['beginsOn'][:16]
                and (not geom or (d['physicalAddress'] or {}).get('geom') == geom))

    def save_event(self, event, group_id, actor_id, event_id=None, picture=None):
        op = 'updateEvent' if event_id else 'createEvent'
        query = SAVE_MUTATION % {
            'op': op,
            'id_decl': '$id: ID!,\n    ' if event_id else '',
            'id_arg': 'eventId: $id,\n        ' if event_id else '',
        }
        keys = ('title', 'description', 'beginsOn', 'endsOn', 'onlineAddress', 'status', 'tags',
                'physicalAddress', 'options', 'metadata', 'draft')
        variables = {k: event[k] for k in keys if k in event}
        variables.update(attributedToId=group_id, organizerActorId=actor_id)
        if event_id:
            variables['id'] = event_id
        if picture:
            variables['picture'] = {'media': {'name': picture['name'], 'alt': 'Event banner',
                                              'file': PICTURE_FIELD}}
        return self.call(query, variables, picture=picture)[op]


# --- main --------------------------------------------------------------------------------------

def event_hash(event):
    return hashlib.sha256(json.dumps(event, sort_keys=True, ensure_ascii=False).encode()).hexdigest()


def match_key(title, begins_on):
    return (title.strip().lower(), begins_on[:16])


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('feeds', nargs='+')
    ap.add_argument('--state', default='state.json')
    ap.add_argument('--dry-run', action='store_true')
    args = ap.parse_args()

    now = datetime.now(timezone.utc)
    state = {}
    if os.path.exists(args.state):
        with open(args.state) as f:
            state = json.load(f)

    api = group_id = actor_id = None
    existing = {}
    if not args.dry_run:
        env = {k: os.environ.get(k, '') for k in ('MBZ_URL', 'MBZ_EMAIL', 'MBZ_PASSWORD', 'MBZ_GROUP', 'MBZ_ACTOR')}
        missing = [k for k, v in env.items() if not v]
        if missing:
            sys.exit('missing environment variables: ' + ', '.join(missing))
        api = Mobilizon(env['MBZ_URL'])
        api.login(env['MBZ_EMAIL'], env['MBZ_PASSWORD'])
        group_name = env['MBZ_GROUP'].lstrip('@')
        group_id = api.group_id(group_name)
        actor_id = api.actor_id(env['MBZ_ACTOR'])
        # Recovers from a lost state: matching events are updated instead of duplicated.
        existing = {match_key(e['title'], e['beginsOn']): e for e in api.group_events(group_name)}

    counts = {'created': 0, 'updated': 0, 'unchanged': 0, 'errors': 0}
    seen = set()
    last_save = 0.0
    streak = 0

    for source in args.feeds:
        log(f'Feed {source}')
        try:
            events = list(parse_feed(load_feed(source), now))
        except Exception as e:
            log(f'  error reading feed: {e}')
            counts['errors'] += 1
            continue
        log(f'  {len(events)} upcoming events')

        for event in events:
            uid = event['uid']
            if uid in seen:
                continue
            seen.add(uid)
            digest = event_hash(event)
            known = state.get(uid)
            if not known:
                match = existing.get(match_key(event['title'], event['beginsOn']))
                if match:
                    known = {'id': match['id'], 'uuid': match['uuid'], 'hash': None}
            if known and known.get('hash') == digest:
                counts['unchanged'] += 1
                continue
            action = 'update' if known else 'create'
            if args.dry_run:
                log(f'  would {action}: {event["title"]} ({event["beginsOn"]})')
                counts['updated' if known else 'created'] += 1
                continue

            picture = None
            source_pic = event.pop('pictureSource', None)
            if source_pic:
                try:
                    picture = download_picture(source_pic['url'])
                except Exception as e:
                    log(f'  could not fetch image {source_pic["url"]}: {e}')

            wait = SAVE_INTERVAL - (time.time() - last_save)
            if wait > 0:
                time.sleep(wait)
            try:
                try:
                    saved = api.save_event(event, group_id, actor_id,
                                           event_id=known['id'] if known else None, picture=picture)
                except Exception as e:
                    # Mobilizon can answer 500 on updates that carry a geom although the update was stored.
                    if not (known and 'HTTP 5' in str(e) and api.update_applied(known['uuid'], event)):
                        raise
                    log(f'  update answered with {e} but was applied')
                    saved = {'id': known['id'], 'uuid': known['uuid']}
            except Exception as e:
                last_save = time.time()
                log(f'  error {action} {uid}: {e}')
                counts['errors'] += 1
                streak += 1
                if streak >= MAX_CONSECUTIVE_ERRORS:
                    log(f'stopping after {streak} consecutive errors')
                    return finish(counts)
                continue
            streak = 0
            last_save = time.time()
            state[uid] = {'id': saved['id'], 'uuid': saved['uuid'], 'hash': digest, 'title': event['title']}
            counts['updated' if known else 'created'] += 1
            log(f'  {action}d: {event["title"]} ({saved["uuid"]})')
            with open(args.state, 'w') as f:
                json.dump(state, f, ensure_ascii=False, indent=1)

    return finish(counts)


if __name__ == '__main__':
    sys.exit(main())
