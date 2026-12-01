import { defineField, defineType } from 'sanity';

/** Blog topics, e.g. "Chronic Care". Each post has one. */
export const category = defineType({
  name: 'category',
  title: 'Topic',
  type: 'document',
  fields: [
    defineField({ name: 'title', type: 'string', validation: (r) => r.required() }),
    defineField({ name: 'slug', title: 'Web address', type: 'slug', options: { source: 'title' }, validation: (r) => r.required() }),
    defineField({ name: 'description', type: 'text', rows: 2, description: 'One sentence shown on the topic page.' }),
    defineField({ name: 'service', title: 'Related service page', type: 'string', description: 'Optional, e.g. /services/primary-preventive-care/diabetes-and-endocrinology/. Shown at the end of posts in this topic.' }),
    defineField({ name: 'order', title: 'Order in the list', type: 'number' }),
  ],
  orderings: [{ title: 'Order', name: 'order', by: [{ field: 'order', direction: 'asc' }] }],
});
