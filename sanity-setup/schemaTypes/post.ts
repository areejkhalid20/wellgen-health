import { defineArrayMember, defineField, defineType } from 'sanity';

/** A blog post (Resources). It goes live on the site at its publish date. */
export const post = defineType({
  name: 'post',
  title: 'Blog post',
  type: 'document',
  groups: [
    { name: 'content', title: 'Content', default: true },
    { name: 'faqs', title: 'FAQs' },
    { name: 'seo', title: 'SEO' },
  ],
  fields: [
    defineField({ name: 'title', type: 'string', group: 'content', validation: (r) => r.required().max(110) }),
    defineField({ name: 'slug', title: 'Web address', type: 'slug', group: 'content', options: { source: 'title', maxLength: 96 }, validation: (r) => r.required(), description: 'The post’s address: wellgen-health.com/blog/<this>/. Don’t change it after publishing.' }),
    defineField({
      name: 'publishedAt', title: 'Publish date', type: 'datetime', group: 'content',
      description: 'The post appears on the website from this date. Pick a future date to schedule it (the site rebuilds every morning).',
      initialValue: () => new Date().toISOString(), validation: (r) => r.required(),
    }),
    defineField({ name: 'category', title: 'Topic', type: 'reference', to: [{ type: 'category' }], group: 'content', validation: (r) => r.required() }),
    defineField({ name: 'excerpt', title: 'Short summary', type: 'text', rows: 3, group: 'content', description: 'One or two sentences shown on post cards.', validation: (r) => r.max(240) }),
    defineField({
      name: 'mainImage', title: 'Main image', type: 'image', group: 'content', options: { hotspot: true },
      fields: [{ name: 'alt', type: 'string', title: 'Describe the image' }],
    }),
    defineField({ name: 'body', title: 'Article', type: 'blockContent', group: 'content' }),
    defineField({
      name: 'faqs', title: 'Questions and answers', type: 'array', group: 'faqs',
      of: [defineArrayMember({
        type: 'object', name: 'faq',
        fields: [
          { name: 'q', title: 'Question', type: 'string', validation: (r) => r.required() },
          { name: 'a', title: 'Answer', type: 'text', rows: 4, validation: (r) => r.required() },
        ],
        preview: { select: { title: 'q', subtitle: 'a' } },
      })],
    }),
    defineField({
      name: 'seo', title: 'SEO', type: 'object', group: 'seo',
      fields: [
        { name: 'title', type: 'string', title: 'SEO title', description: 'Up to 60 characters. Leave empty to use the post title.', validation: (r) => r.max(70) },
        { name: 'description', type: 'text', rows: 3, title: 'Meta description', description: '120–160 characters.', validation: (r) => r.max(170) },
        { name: 'focusKeyword', type: 'string', title: 'Focus keyword' },
        { name: 'keywords', type: 'array', title: 'Keywords (9)', of: [{ type: 'string' }], options: { layout: 'tags' } },
      ],
    }),
    defineField({ name: 'wpId', title: 'WordPress ID', type: 'number', readOnly: true, hidden: true }),
  ],
  orderings: [{ title: 'Newest first', name: 'newest', by: [{ field: 'publishedAt', direction: 'desc' }] }],
  preview: {
    select: { title: 'title', date: 'publishedAt', topic: 'category.title', media: 'mainImage' },
    prepare: ({ title, date, topic, media }) => ({
      title,
      subtitle: [date ? new Date(date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : 'No date', topic].filter(Boolean).join(' · '),
      media,
    }),
  },
});
